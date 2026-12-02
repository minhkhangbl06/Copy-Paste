# API Hệ thống Quản lý Khách sạn (Laravel 12)

Tài liệu endpoint và quy tắc đối chiếu mã trong workspace ngày 01/12/2026, gồm thay đổi local sau bản HotelUpdate đã push; không đồng nghĩa mọi thay đổi đã có trên GitHub. Nguồn xác định route là [routes/api.php](HotelReservation/backend/routes/api.php); validation và quyền chi tiết nằm trong controller, middleware và policy. Hướng dẫn chạy/test ở [README.md](README.md), kiến trúc và nhật ký ở [PROJECT_CONTEXT.md](PROJECT_CONTEXT.md). Việc đối chiếu tài liệu không thay thế kết quả kiểm thử.

Backend dùng **PHP 8.2+**, **Laravel 12**, **Laravel Sanctum** và cơ sở dữ liệu qua Laravel Migrations (mặc định SQLite cho phát triển/kiểm thử; có thể cấu hình MySQL/SQL Server qua `.env`).

> **Lưu ý về file SQL và ERD ở thư mục gốc:** `hotel_database_sqlserver.sql`, `erd_done.drawio` và `erd_done.drawio.png` đã được cập nhật đồng bộ với các bảng nghiệp vụ/xác thực hiện có của Laravel migrations; nguồn schema thực thi trực tiếp của ứng dụng vẫn được quản lý qua `HotelReservation/backend/database/migrations/`.

## Cài đặt & Khởi chạy

Theo [hướng dẫn README](README.md): chỉ tạo `.env`/APP_KEY cho môi trường mới, giữ cấu hình/key cũ; kiểm tra DB đích trước `migrate`. `setup.bat` giữ `.env`/key hiện có và chạy `migrate --force`, không seed. Migration có backfill cọc thực nhận có điều kiện và dừng khi mã giao dịch trùng; không gọi mọi migration là không động dữ liệu. Command `bookings:reconcile-deposits` và `payments:reconcile-duplicate-transactions` chỉ liệt kê đối soát, chạy từ backend. Seed/reset chỉ DB demo mới hoặc được phép, không dùng DB đang vận hành để thử.

API mặc định `http://127.0.0.1:8000/api`. Với frontend server root `HotelReservation/frontend`, vào `/guest/index.html`, `/staff/login.html`. Nếu dùng Live Server với root khác, đường dẫn thay đổi theo root; xem README. Cấu hình host API ở Guest `assets/js/guest-config.js` và Staff `js/config.js`; đổi cổng frontend không tự đổi cổng API.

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
| `admin@hotel.com` | `admin` (mật khẩu `password`) |

DatabaseSeeder hiện khai báo 10 phòng `101/102/103/201/202/203/301/302/401/402`, 5 hạng và tự nạp 21 ảnh mẫu cho 5 hạng từ `database/seeders/assets/room-types/` (nếu hạng chưa có ảnh). RoleAndUserSeeder riêng chỉ khai báo sáu tài khoản role cơ bản (không guest2/admin root); hai seeder không có tài khoản role `manager` riêng. Đây là cấu hình mẫu trong source, DB runtime có thể khác; không chạy seed để thống kê hoặc khôi phục tài khoản đang dùng.

## Định dạng phản hồi chuẩn

- Thành công: `{ "status": "success", "message": "...", "data": ... }`
- Lỗi nghiệp vụ thường có `{ "status": "error", "message": "..." }`; lỗi validate `422` có `message`, `errors` theo field. Lỗi Laravel/framework có thể không có `status`; client phải kiểm tra HTTP status. Logout `204` không có JSON body.

Gửi `Accept: application/json`, `Content-Type: application/json` cho JSON, `Authorization: Bearer <access_token>` cho endpoint bảo vệ; upload dùng multipart và để client tự đặt boundary. `401`: thiếu/sai/hết hạn token; `403`: inactive hoặc thiếu role/policy; `404`: tài nguyên không tồn tại; `409`: xung đột dữ liệu/guard lịch sử/tiền/trạng thái, tải lại và xử lý nguyên nhân; `422`: validation hoặc điều kiện nghiệp vụ không hợp lệ; `429`: throttle. Không biến lỗi mạng/5xx thành thành công hoặc tự lặp mutation tài chính.

Mọi quyền dưới đây áp dụng tài khoản active qua `auth:sanctum,active` trừ GET công khai/auth công khai. `RequireRole` cho Manager qua route có Admin; riêng kiểm tra role chính xác trong controller/UI vẫn có thể chặn (bảo trì phòng, panel hạng/hero). Policy còn kiểm tra quyền sở hữu Guest. Capabilities không cấp quyền bỏ qua kiểm tra backend.

## Danh sách Endpoint (`HotelReservation/backend/routes/api.php`)

### 1. Xác thực (`/api/auth`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `POST /api/auth/register` | Công khai (throttle 10/15 phút). JSON `name` (2–255 ký tự), `email`, `password` (ít nhất 8 ký tự, tối đa 72 bytes, không null byte), `phone` tùy chọn. Không nhận `role`; luôn tạo `guest` ACTIVE, trả `201` với token/user. |
| `POST /api/auth/login` | Công khai (`throttle:login`: 30 lần/15 phút theo IP và 10 lần/15 phút theo tài khoản). JSON `email`, `password`. Trả `200` với `access_token`, `token_type: "Bearer"`, `expires_in: 28800`, `user`. |
| `GET /api/auth/me` | `auth:sanctum`, `active`. Trả thông tin tài khoản hiện tại (`Cache-Control: no-store`). |
| `POST /api/auth/logout` | `auth:sanctum`, `active`. Thu hồi các token của tài khoản, trả `204`. |

Không có API forgot/reset password hoặc profile update/reviews. Recovery ngoài scope: Guest đã gỡ link/trang/script riêng, Staff chưa từng có link; không có form recovery đang hoạt động/chờ phát triển. Các màn hình profile/review vẫn trong phạm vi dự án nhưng chưa có API ghi.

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

Ví dụ body tạo booking nhiều phòng (thay ID/ngày bằng phòng và lịch trống thực tế, không dùng số phòng làm ID):

```json
{
  "room_ids": [1, 2],
  "check_in_date": "2027-01-10",
  "check_out_date": "2027-01-12",
  "guests": 3,
  "guest_name": "Khách thử",
  "guest_phone": "0901234567"
}
```

Giá, cọc và mã booking do server tính/cấp. `deposit_amount` là cọc yêu cầu, không phải số đã thu; chỉ có cọc thực nhận khi `deposit_received_at` được xác nhận, với số tiền `deposit_paid_amount`. Tạo booking không thực hiện chuyển tiền. Frontend phải kiểm tra lại danh sách booking nếu mất response, không tự gửi lại ngay để tránh tạo trùng.

### 4. Dịch vụ & Đơn dịch vụ (`/api/services`, `/api/service-orders`, `/api/staff/service-orders`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/services`, `GET /api/services/{id}` | Công khai. Danh mục và chi tiết dịch vụ. |
| `GET /api/staff/services` | `admin`, `manager` active. Danh sách quản trị cả dịch vụ ngừng phục vụ; lọc `search`, `category`, `is_available=0/1`; trả `categories` và `capabilities` cho từng dịch vụ. |
| `POST /api/services` | `admin`, `manager` active. Tạo dịch vụ mới. |
| `PATCH /api/services/{id}` | `admin`, `manager` active. Sửa từng trường; có bất kỳ dòng đơn dịch vụ nào thì khóa tên/đơn vị, kể cả đơn đã hủy/đã giao và lượt ở hoàn tất. Gửi nguyên tên/đơn vị hiện có vẫn sửa các trường khác được. |
| `DELETE /api/services/{id}` | `admin`, `manager` active. Chỉ xóa dịch vụ chưa có bất kỳ dòng đơn nào, active hoặc inactive; không xóa/null dữ liệu con. Bị dùng hoặc xung đột FK đã biết trả `409`, không tồn tại trả `404`. |
| `GET /api/service-orders` | `service_staff`, `receptionist`, `admin`, `manager`. Danh sách đơn dịch vụ. |
| `GET /api/bookings/{booking_id}/service-orders` | `guest` (chỉ booking sở hữu), `receptionist`, `admin`, `manager`; yêu cầu tài khoản active. Toàn bộ đơn thuộc booking, gồm đã thanh toán, trả riêng và đã hủy; vẫn xem được sau checkout. Không mở quyền đọc danh sách Staff cho Guest/Billing. |
| `POST /api/service-orders` | `guest`, `receptionist`, `admin`, `manager`. Kiểm tra quyền sở hữu booking, trạng thái `checked_in`, phòng thuộc booking đang `occupied`, và dịch vụ `is_available = true` trong transaction. |
| `POST /api/staff/service-orders` | `receptionist`, `admin`, `manager`. Dùng chung luồng tạo đơn dịch vụ chặt như trên (yêu cầu chỉ định phòng). |
| `PATCH /api/service-orders/{id}/status` | `service_staff`, `receptionist`, `admin`, `manager`. Cập nhật trạng thái phục vụ. |
| `POST /api/service-orders/{id}/post-delivery-adjustment` | `admin`, `manager`. Điều chỉnh đơn delivered riêng: `reason` trim ít nhất 3, tối đa 500 ký tự; `action=cancel` mặc định hoặc `adjust_amount` kèm `adjusted_amount>=0`; lưu audit. Chặn booking kết thúc, SO trả riêng đã paid, invoice đã phát sinh payment/paid/closed. |
| `POST /api/service-orders/{id}/pay` | `billing`, `receptionist`, `admin`, `manager`. Thanh toán riêng một đơn dịch vụ. |

Danh mục dịch vụ không thay schema. `name` trim, bắt buộc, tối đa 255; `category` nullable tối đa 100; `price` không âm, tối đa 9999999999.99 và 2 chữ số thập phân; `unit` trim không rỗng tối đa 50 (bỏ qua khi tạo dùng mặc định “lần”); `description` nullable; `is_available` boolean. Không ép tên duy nhất. PATCH dùng chung validation tạo, chỉ kiểm tra trường gửi. Giá/nhóm/mô tả/tình trạng vẫn sửa khi đã có đơn; không sửa giá từng món, tổng đơn, hóa đơn, payment hoặc thuế cũ. Nhóm/mô tả là thông tin hiện tại, không phải lịch sử; muốn đổi tên/đơn vị sau sử dụng thì ngừng dịch vụ cũ và tạo mới.

Danh sách quản trị trả `data:[service,...]` và `categories` ở cấp response; mỗi service có `capabilities.can_change_identity`, `can_delete`, `identity_reason`, `delete_reason`. Flags false khi có bất kỳ order item, không lọc trạng thái. UI dùng flags để khóa tên/đơn vị/Xóa và giải thích ngay tại dòng/form, còn backend revalidate dưới khóa Service. Không có quyền bỏ qua guard bằng capabilities cũ. Ví dụ payload tạo: `{"name":"Dịch vụ thử","price":10000,"unit":"lần","category":"test","description":null,"is_available":true}`; tự đặt tên để nhận diện dữ liệu thử.

Trang Guest `pages/services.html` và `pages/service-history.html` yêu cầu đăng nhập; đặt dịch vụ còn yêu cầu có booking đang lưu trú. Điều này không thay đổi tính công khai của API đọc danh mục `/api/services`. Trang lịch sử vẫn đọc được các booking thuộc khách sau checkout qua endpoint riêng bên dưới.

GET công khai giữ `search`, `category`, mặc định chỉ available và `all=1` xem cả ngừng phục vụ; không trả capabilities hoặc quyền quản trị. Guest/Staff picker dùng GET mặc định. `all=1` không cấp quyền mutate. PATCH/DELETE lấy khóa Service trong transaction trước khi đọc lại quan hệ; tạo SO dùng cùng khóa Service trước kiểm tra available/lấy giá server/tạo item. Mất/ngừng dịch vụ khi tạo SO trả `422` thân thiện và rollback toàn bộ đơn nhiều món. Các đơn đã có vẫn xem/xử lý sau ngừng theo ràng buộc trạng thái/checkout/paid hiện có. Test SQLite kiểm tra lock intent và hai thứ tự tuần tự, không chứng minh row-lock concurrency MySQL/SQL Server.

Lịch sử theo booking trả `{ "status": "success", "data": [order, ...] }`, sắp mới nhất trước (created_at, rồi ID). Mỗi order có món và tên/đơn vị dịch vụ, phòng và phân phòng; không kèm payment, thông tin tài khoản khách hoặc toàn bộ booking. Booking không có đơn trả mảng rỗng; Guest xem booking người khác bị `403`, booking không tồn tại `404`. GET này chỉ đọc, không tính lại/phát hành hóa đơn hoặc thay trạng thái. API tạo **đơn dịch vụ** vẫn yêu cầu booking đang lưu trú như trước.

Ví dụ body tạo một SO nhiều món, cùng booking và phòng (thay các ID bằng dữ liệu thực tế; phòng phải thuộc lượt lưu trú đang ở):

```json
{
  "booking_id": 8,
  "room_id": 1,
  "charge_to_room": true,
  "items": [
    {"service_id": 1, "quantity": 2},
    {"service_id": 2, "quantity": 1}
  ]
}
```

Server đọc giá từ danh mục và chốt vào món trong đơn; không nhận giá client làm giá thanh toán. Luồng phục vụ: `pending` → `confirmed` → `in_progress` → `delivered`; `cancelled` là đơn hủy, không dùng trạng thái `preparing`. Việc chuyển trạng thái phải tuân thủ guard của controller. Tạo SO chưa có cơ chế idempotency bảo đảm chống trùng khi mất response; không tự retry mutation chỉ vì lỗi mạng.

### 5. Hóa đơn, Thanh toán & Buồng phòng (`/api/invoices`, `/api/bookings/{booking_id}/*`, `/api/staff/housekeeping/tasks`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/bookings/{booking_id}/invoice/preview` | `guest` (chủ booking), `receptionist`, `billing`, `admin`, `manager`. Bảng kê chi tiết từng đêm, dịch vụ, phụ thu trả muộn (theo tổng giá các phòng trong `booking_rooms`), chỉ khấu trừ cọc đã xác nhận nhận. |
| `POST /api/bookings/{booking_id}/late-checkout` | `billing`, `receptionist`, `admin`, `manager`. Tính phụ thu trả muộn theo múi giờ `Asia/Ho_Chi_Minh` (ân hạn đến 12:30; 30% đến 15:00; 50% đến 18:00; 100% sau 18:00). |
| `POST /api/bookings/{booking_id}/invoice` | `billing`, `receptionist`, `admin`, `manager`. Xuất hoặc tính lại hóa đơn còn mở (kể cả sau khi đã thu một phần); chặn `409` nếu hóa đơn đã đóng/đã hủy hoặc tổng mới thấp hơn số tiền đã thu. |
| `GET /api/invoices`, `GET /api/invoices/{id}` | `guest` (chỉ hóa đơn của mình), `billing`, `receptionist`, `admin`, `manager`. |
| `POST /api/invoices/{id}/pay` | `billing`, `receptionist`, `admin`, `manager`. JSON bắt buộc `amount>=1`, `payment_method` (`cash`, `credit_card`, `bank_transfer`, `vnpay`, `momo`), `transaction_code` trim không rỗng tối đa 100; `notes` tùy chọn. Chặn vượt số dư/đã đủ; gửi lại cùng mã/invoice/số tiền/phương thức trả khoản cũ trong điều kiện còn được phép, mã dùng cho giao dịch khác trả 409. |
| `POST /api/invoices/{id}/close` | `billing`, `admin`, `manager`. Đóng hóa đơn đã thu đủ và hoàn tất checkout qua `BookingLifecycleService`. |
| `GET /api/staff/housekeeping/tasks`, `PATCH /api/staff/housekeeping/tasks/{id}` | `housekeeping`, `receptionist` (chỉ xem), `admin`, `manager`. Theo dõi và hoàn tất dọn phòng (`pending` → `in_progress` → `done`). |

## Kiểm thử

Xem [README — hướng dẫn kiểm thử](README.md#hướng-dẫn-kiểm-thử) cho các khối lệnh độc lập từ đúng thư mục. Backend full `php artisan test --compact` trong backend dùng SQLite memory theo phpunit.xml (Unit/Feature, không browser E2E). Frontend full từ root gồm cả Guest/Staff globs, cần `npm --prefix HotelReservation/backend/tests/Api ci`, cài Chromium và TEMP cho room/catalog browser tests trước. API Playwright cần DB SQLite temp mới/đường dẫn tuyệt đối, env testing/sqlite/DB_URL rỗng **trước** migrate --seed, server riêng 8081/reuseExistingServer=false. Không reuse DB demo/server 8000. Không có lần chạy API Playwright mới trong task docs.

Workflow đã được đồng bộ từ bản integration của PR #44: cài dependency/Chromium và export TEMP trước test frontend. Trước lần push ngày 01/12, backend 188 tests / 2.336 assertions và frontend Guest+Staff 66/66 đạt tại local. Đây không phải kết quả CI của commit mới; CI PR #44 trước đó thuộc phiên bản cũ, không thay thế kiểm tra bản mới. Chi tiết nguồn và phạm vi test ở [PROJECT_CONTEXT.md](PROJECT_CONTEXT.md#nghiệm-thu-kết-quả-được-báo-cáo-và-phần-chưa-kiểm-chứng).

## Tổng tiền thu từ lưu trú đã hoàn tất

`GET /api/staff/reports/completed-stay-receipts` là API chỉ đọc, yêu cầu `auth:sanctum`, tài khoản active và role `receptionist,billing,admin,manager`. Không cấp thêm quyền đọc chi tiết service-orders cho billing.

Phạm vi **toàn thời gian**, không lọc kỳ. Chỉ cộng booking `checked_out` có invoice `paid`, `closed_at` và đủ chứng từ khớp: cọc thực nhận `Booking::confirmedDepositAmount()` một lần + tổng Payment `success` của invoice + tổng Payment `success` của dịch vụ trả riêng (`charge_to_room=false`, `is_paid=true`, không cancelled). Các đợt thanh toán trước khi tất toán vẫn được cộng; không cộng thêm tổng invoice/SO, không dùng cọc yêu cầu và không suy đoán khoản thu từ cờ paid. Invoice tổng 0 không cần payment.

Ví dụ response (số minh họa, không phải dữ liệu demo hiện tại):

```json
{
  "status": "success",
  "data": {
    "scope": "all_time",
    "complete": true,
    "checked_out_bookings_count": 2,
    "verified_bookings_count": 2,
    "reconciliation_bookings_count": 0,
    "verified_total": "331.00",
    "breakdown": {
      "deposit": "100.25",
      "invoice_payments": "200.30",
      "separate_service_payments": "30.45"
    }
  }
}
```

Tiền trả dạng chuỗi decimal 2 chữ số, cộng bằng đơn vị 0,01 phía server.

`reconciliation_bookings_count` đếm **booking unique**, gồm thiếu invoice/trạng thái paid/closed_at, payment invoice thiếu/lệch total, cọc lệch deposit_deducted hoặc thiếu thời điểm nhận, SO trả riêng thiếu/lệch payment, payment không dương, gắn đồng thời hai nguồn hoặc trùng transaction_code, payment SO charge-to-room/cancelled, SO trả riêng vẫn có trong items hóa đơn. Mỗi booking lỗi bị loại toàn bộ khỏi `verified_total` và breakdown; `checked_out_bookings_count = verified_bookings_count + reconciliation_bookings_count`. Khi có lỗi, `complete=false`: UI ghi rõ **Đã xác minh · Chưa đầy đủ**, hiển thị số lượt cần đối soát; không fallback sang tổng hóa đơn. Không trả dữ liệu khách/đơn chi tiết.

Chưa có API báo cáo theo kỳ, danh sách lỗi từng booking hoặc công cụ đối soát/sửa chứng từ. KPI Billing khác phạm vi: successful invoice payments của invoice không cancelled + snapshot `deposit_deducted` một lần mỗi booking (lấy lớn nhất nếu invoice trùng), gồm cả thu một phần, không dịch vụ trả riêng và không yêu cầu checked_out. Chi tiết hóa đơn tách: trước cọc = total_amount + deposit_deducted; sau cọc = total_amount; đã trả sau cọc = payment invoice success; còn phải thu = max(0,total_amount − đã trả); tổng thu theo hóa đơn = snapshot cọc + đã trả. Không nhầm hai KPI với số dư phải thu hoặc phục dựng payment thiếu từ nhãn paid/closed.

## Hạng phòng, ảnh và hero

Nguồn: [RoomTypeController](HotelReservation/backend/app/Http/Controllers/Api/RoomTypeController.php), [SiteSettingController](HotelReservation/backend/app/Http/Controllers/Api/SiteSettingController.php), [RequireRole](HotelReservation/backend/app/Http/Middleware/RequireRole.php). GET dưới đây công khai; mutation có auth+active+`role:admin`, **thực tế cho cả Manager** qua middleware. Dashboard `main.js` và `admin-room-types.js` chỉ hiện panel khi role chính xác `admin`; Manager không có panel hạng/ảnh/hero hiện tại. Đây là lệch API/UI đang có, không phải cam kết UI/quyền mới.

| Phương thức & đường dẫn | Contract |
| --- | --- |
| `GET /api/room-types` | Danh sách hạng, images và rooms_count, sắp base_price. |
| `GET /api/room-types/{id}` | Chi tiết hạng; 404 nếu thiếu. |
| `POST /api/room-types` | Tạo hạng, JSON; thành công 201. Không tạo phòng vật lý kèm theo. |
| `PATCH /api/room-types/{id}` | Sửa hạng, JSON một phần; có `sync_room_prices` tùy chọn như guard bên dưới. |
| `POST /api/room-types/{id}/images` | Multipart `images[]`, `alt_text` tùy chọn; nhận alias một file `image` nếu không có images. Thành công 201, trả hạng/images mới. |
| `PATCH /api/room-types/{id}/images/{imageId}/primary` | Không cần body; đặt ảnh thuộc hạng làm đại diện. |
| `DELETE /api/room-types/{id}/images/{imageId}` | Xóa ảnh và file; nếu ảnh đại diện bị xóa chọn ảnh còn lại theo sort_order/id. |
| `GET /api/room-types/{id}/images/{imageId}/file` | File công khai, kiểm tra ảnh thuộc hạng và file tồn tại, thiếu trả 404. |
| `GET /api/settings/hero-image` | Metadata `image_url`, `alt_text`, `is_custom`; không có custom thì URL null để frontend dùng ảnh mặc định. |
| `GET /api/settings/hero-image/file` | File custom công khai; không có custom/file trả 404, không trả file mặc định. |
| `POST /api/settings/hero-image` | Multipart `image` và/hoặc `alt_text`; thay ảnh xóa file custom cũ, cũng cho cập nhật chỉ alt text. |
| `DELETE /api/settings/hero-image` | Xóa setting/file custom và trả metadata mặc định; frontend khôi phục ảnh mặc định. |

Không có endpoint xóa hạng phòng. POST hạng bắt buộc `name` unique tối đa 100, `base_price>=0`, `max_guests` integer 1–20. Tùy chọn `bed_count` 1–10 (mặc định 1), `bed_type` tối đa 50 (mặc định King), `area_sqm` 1–500 nullable, `amenities` array chuỗi tối đa 50 mỗi phần tử, `description` nullable tối đa 2000. Tên trim, amenities bỏ trùng. PATCH kiểm tra các field gửi: name/base_price/max_guests/bed_count/bed_type không rỗng nếu gửi; area/amenities/description nullable. **PATCH** base_price giới hạn 9999999999.99 và tối đa hai số lẻ; POST hiện chỉ validate numeric/min, không tự mô tả POST có cùng guard precision với PATCH.

Dashboard nhập `amenities` bằng checkbox có nhãn tiếng Việt (ví dụ Điều hòa gửi `ac`), kèm ô Tiện nghi khác nhận tên thông thường phân cách bằng dấu phẩy. Frontend gộp/bỏ trùng rồi gửi mảng chuỗi; tiện nghi đã lưu ngoài danh sách vẫn được giữ để chọn. Đây chỉ là thay đổi nhập liệu, không thêm enum tiện nghi, endpoint hoặc migration; giới hạn 50 ký tự/phần tử vẫn do backend kiểm tra.

Ví dụ payload tạo hạng (tự đặt tên mới trên DB thử):

```json
{"name":"Hạng thử tài liệu","base_price":700000,"max_guests":2,"bed_count":1,"bed_type":"Queen","area_sqm":25,"amenities":["wifi"],"description":"Dữ liệu thử"}
```

Sync chỉ thực hiện khi PATCH gửi `sync_room_prices=true` **và có `base_price`**. Không sync thì giá riêng Room giữ nguyên. Guard dùng chung RoomManagementRules, khóa hạng rồi toàn bộ phòng theo ID; kiểm tra mọi phòng có giá khác trước ghi. Một phòng còn fallback/thiếu snapshot giá trả 409 và rollback toàn bộ cả name/base_price hạng, tên tương thích và giá phòng; không backfill/tính lại lịch sử. Đổi tên hạng có cập nhật trường room_type tương thích của Room. Giá booking/đêm/cọc/invoice/items/payment đã lưu không được viết lại bởi thao tác quản trị giá này.

Ảnh hạng tối đa **5 ảnh tổng cộng/hạng**, mỗi lần upload 1–5 nhưng phải còn chỗ; `images.*` là image, mimes jpg/jpeg/png/webp, max4096 KB mỗi file; alt_text nullable tối đa 255, rỗng thì dùng tên hạng. Khi chưa có đại diện, ảnh đầu được chọn. Hero dùng cùng image/MIME/4096 KB, alt_text tối đa 255; image bắt buộc nếu thiếu alt_text, alt text rỗng về mô tả mặc định. Đây là file raster, không nhận SVG. Ảnh lưu disk `public` tại room-types/{id} hoặc hero, seed không có ảnh. API URLs phục vụ file trực tiếp nên không bắt buộc `php artisan storage:link` khi dùng các endpoint này; storage link chỉ liên quan nếu triển khai URL storage trực tiếp khác.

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

Giá riêng và `PATCH /api/room-types/{id}` với `sync_room_prices=true` cùng `base_price` dùng chung `RoomManagementRules::priceReasons`. Các calculator dùng snapshot booking_rooms/room_nights được phép đổi giá cho đặt mới. Chặn legacy thiếu booking_rooms; chặn snapshot thiếu giá/ngày; chặn khi calculator có thể fallback sang Room hiện tại (gồm tổng đêm bằng 0 hoặc tất cả allocation cancelled khi có legacy room_id). Vẫn chặn trường hợp chưa chứng minh an toàn dù invoice đã paid/closed; không backfill hoặc sửa calculator. Snapshot giá 0 không có fallback Room vẫn được phép. Giá cơ bản giữ quy tắc cuối tuần hiện có; không ghi lại booking/đêm/cọc/invoice/payment.

Sync hạng khóa hạng rồi tất cả phòng theo ID trong một transaction, kiểm tra mọi phòng có giá thay đổi trước lần ghi đầu tiên; một phòng bị chặn trả 409 và giữ nguyên cả name/base_price của hạng cùng mọi giá phòng. Tạo/đổi hạng phòng dùng cùng thứ tự hạng → Room; tạo booking vẫn khóa Room tăng dần, kiểm tra active/xung đột sau khóa. Không bulk update bỏ qua guard giá. `GET /api/rooms` vẫn trả inventory đầy đủ cho vận hành/lịch sử; Guest catalog và picker Staff mới lọc inactive, `/rooms/available` và backend tạo booking/check-in tiếp tục chặn inactive.

Giao diện `staff/rooms.html`: chọn hạng chỉ điền giá gợi ý khi tạo mới với ô giá đang trống; đổi hạng không ghi đè giá đã nhập hoặc giá phòng đang sửa. Nút **Dùng giá hạng** chủ động lấy lại base_price. Ảnh lấy chung từ hạng. Hướng dẫn tự kiểm tra ở [checklist public](#tu-kiem-tra-quan-tri).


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

Theo báo cáo worker ngày 30/11: Laravel SQLite memory kiểm tra revalidation, lock intent và hai thứ tự booking/delete mô phỏng; Chromium dùng HTTP assets/API mock chặn ghi demo. Không phải simultaneous nhiều connection MySQL/SQL Server hoặc browser-to-Laravel E2E, không chạy lại trong lần sửa docs này. Xem [checklist public](#tu-kiem-tra-quan-tri) và [trạng thái/test](README.md).

<a id="tu-kiem-tra-quan-tri"></a>

## Tự kiểm tra quản trị

Checklist này là hướng dẫn tự kiểm tra, **không phải kết quả đã đạt**. Dùng DB thử riêng được phép, tự tạo/chọn phòng, dịch vụ và booking thử có ghi nhận trước/sau; không dùng booking đang vận hành, không tạo legacy hỏng hoặc sync hạng chứa dữ liệu demo chỉ để thử guard. Không cần seed/reset DB đang dùng. Dùng các role có sẵn do người quản lý môi trường cấp, không cần tạo tài khoản trên demo để hoàn thành checklist.

### Quản lý phòng

1. Đăng nhập Admin rồi Manager, mở `staff/rooms.html`; thử role khác để kiểm tra menu/đường vào và API bị từ chối. Tạo số phòng thử chưa tồn tại, chọn hạng có sẵn, tầng và giá; phòng mới active/available, ảnh theo hạng. Không giả định ID phòng trùng số phòng.
2. Trong form mới, chọn hạng khi giá trống để nhận gợi ý; nhập giá riêng rồi đổi hạng phải giữ giá. Dùng giá hạng chỉ thay khi chủ động bấm; mở Sửa giữ giá phòng hiện có. Lọc số/hạng/active kiểm tra đúng phòng vừa tạo.
3. Thử bỏ trống, số trùng cả inactive, tầng âm/lẻ, giá âm/quá hai số lẻ; 422 hoặc validation UI không báo thành công, giữ input khi API lỗi. Không gửi `status` hoặc tên hạng thay `room_type_id` ở API quản trị.
4. Trên phòng thử chưa ràng buộc, ngừng rồi kích hoạt lại; inactive không được chọn/đặt mới Guest/Staff. Ngừng/kích hoạt không tự đổi trạng thái vận hành hoặc booking cũ.
5. Tạo booking thử hợp lệ bằng workflow thông thường để kiểm tra số/hạng bị khóa và lý do cạnh field/Xem lý do. Booking tương lai/chưa xử lý chặn sửa tầng/ngừng; sau hủy/hoàn tất, lịch sử vẫn khóa identity/Xóa nhưng không tự khóa ngừng nếu không còn guard khác. Không cần tạo dữ liệu lỗi để thử.
6. Ghi số tiền booking/đêm/cọc/hóa đơn/payment trước đổi giá được phép, so sau và kiểm tra booking thử mới dùng giá mới. Chỉ thử sync trên hạng riêng trong DB test: đủ snapshot thì cho phép; nếu dữ liệu hiện có đã bị guard chặn, xác nhận 409 và toàn bộ hạng/phòng không thay đổi. Không sửa dữ liệu legacy/DB demo để ép xuất hiện lỗi; nếu thiếu fixture an toàn thì ghi **chưa kiểm chứng** guard/rollback.
7. Với phòng thử hoàn toàn chưa dùng, bấm Xóa kiểm tra đúng số; Giữ lại/Escape không xóa, xác nhận chỉ xóa phòng đó và giữ hạng/ảnh. Thử cả active/inactive. Với phòng có lịch sử nút khóa và lý do rõ; list cũ không vượt guard backend, lỗi 409/404 yêu cầu tải lại.
8. Kiểm tra mobile, bàn phím, đóng/mở dialog, năm nhóm lý do và không gửi lặp khi đang lưu/xóa; lỗi giữ input/list. Chưa có môi trường nhiều connection thì không ghi concurrency đạt.

Theo xác nhận người dùng 30/11, chỉ bốn nhóm thao tác đầu (mở/tạo Admin/Manager; giá; validation; ngừng/kích hoạt phòng chưa ràng buộc) đã đạt. Các bước lịch sử/guard giá/sync/Xóa/lý do còn chờ xác nhận, không lấy test tự động thay nghiệm thu.

### Danh mục dịch vụ

1. Admin/Manager mở `staff/service-catalog.html`, tìm/lọc tên/nhóm/tình trạng; role khác không được quản trị UI/API. Phân biệt với `staff/services.html` xử lý đơn.
2. Tạo dịch vụ thử chưa dùng; sửa name/unit/category/price/description/availability. Thử tên/đơn vị trống, giá âm/quá precision, lỗi mạng/422; form giữ dữ liệu và không báo thành công giả.
3. Ngừng/kích hoạt và kiểm tra picker Guest/Lễ tân chỉ có available; list picker cũ không vượt backend, một món ngừng/mất phải rollback cả đơn nhiều món. Chỉ thử trên dữ liệu riêng, không thay catalog đang phục vụ khách thật.
4. Dùng dịch vụ thử trong một SO của booking thử đang ở, ghi item price/amount/tổng SO/hóa đơn/payment. Sau dùng, tên/đơn vị/Xóa khóa kể cả đơn hủy hoặc lượt ở hoàn tất; UI giải thích ngay dưới thao tác và trong form Sửa, không cần hover nút disabled. Gửi nguyên identity vẫn sửa field khác được; backend chặn request đổi identity từ list cũ.
5. Sửa giá/nhóm/mô tả/available được phép; so tiền/chứng từ cũ giữ nguyên, SO mới dùng giá server mới. Muốn đổi tên/đơn vị sau dùng thì ngừng cũ+tạo mới. Ngừng không hủy/ẩn SO cũ; tiếp tục workflow theo trạng thái/thanh toán cho phép.
6. Dịch vụ thử chưa có item (active/inactive) được Xóa có xác nhận; hủy/Escape không gửi DELETE. Đã dùng thì 409, không cascade/null lịch sử. Tình huống list cũ phát sinh sử dụng vẫn phải bị chặn sau kiểm tra lại.
7. Kiểm tra mobile, Tab/Shift+Tab/Enter/Escape, mô tả lý do, trạng thái đang gửi, retry sau lỗi; mở dịch vụ chưa dùng/form Thêm không giữ lý do khóa từ dịch vụ trước. Assertions mô tả truy cập không thay cho thử screen reader thực.

Đợt kiểm thử lại số 1 ngày 01/12 đã được người dùng xác nhận đạt: đăng ký/validation, đăng nhập đúng/sai, đăng xuất, menu và quyền truy cập Staff, điều hướng mobile và không còn liên kết quên mật khẩu. Trang dịch vụ Guest yêu cầu đăng nhập được người dùng chấp nhận. Catalog/lý do khóa mới chỉ được xem qua giao diện, chưa suy thành nghiệm thu đầy đủ các guard hoặc nghiệp vụ. Các đợt kiểm thử lại 2–8 đang chờ; không có luồng recovery để nghiệm thu. Chi tiết mốc và phạm vi ở PROJECT_CONTEXT.md.
