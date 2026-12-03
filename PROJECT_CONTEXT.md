# Project context — Hotel Reservation & Guest Service Management

Hiện trạng được đối chiếu với mã đang có trong workspace ngày 01/12/2026, gồm các thay đổi local sau snapshot HotelUpdate `7c9e9280dc64d5d8e0e796f8b6af3d58bbb72b1e`. Khi bàn giao phải phân biệt mã local, nhánh đã push và bản CI theo commit tương ứng. Nghiệm thu thủ công và kết quả test được ghi riêng bên dưới theo phạm vi; lần cập nhật tài liệu này không chạy lại test/server/migration/seed hoặc kiểm toán database runtime.

[README.md](README.md) là hướng dẫn cài/chạy, seed, test và bảng kết quả được báo cáo. [API.md](API.md) là tham chiếu endpoint/quyền/payload/ràng buộc và checklist public; không duy trì một bảng API thứ hai trong context này.

## Kiến trúc và phạm vi hiện tại

Backend PHP 8.2+/Laravel 12, Sanctum Bearer token, migrations là schema thực thi. SQLite dùng local/test; cấu hình database có thể chọn MySQL/SQL Server, nhưng không suy khả năng cấu hình thành bằng chứng đã kiểm chứng trên các DB này. Các file ở gốc gồm `hotel_database_sqlserver.sql`, `erd_done.drawio` và `erd_done.drawio.png` đã được đồng bộ lại ngày 01/12/2026 theo tên bảng, cột, khóa và quan hệ trong `HotelReservation/backend/database/migrations/` (và dữ liệu mẫu `DatabaseSeeder.php`) để phục vụ tài liệu và tham khảo SSMS.

Guest và Staff dùng HTML/CSS/Vanilla JS, gọi Laravel qua lớp API dùng chung. Root static server là `HotelReservation/frontend`; Guest vào `/guest/index.html`, tìm phòng `/guest/pages/rooms.html`, Staff vào `/staff/login.html`. CSS/JS Guest trang con đi qua `../assets/`, Staff dùng `css/` và `js/`. Màu hiện hành Moss `#214235`/Warm Ivory `#FAF8F5`, font Be Vietnam Pro/Noto Sans.

Luồng HTTP: route → auth/active/role và policy → controller trong `app/Http/Controllers/Api/` → service nghiệp vụ → transaction/model/database → response → API client và màn hình. Đăng nhập đúng tại `/api/auth/login`; đăng ký/logout/me cùng prefix `/api/auth`. Guest chỉ truy cập booking/hóa đơn của mình qua policy. Staff UI ẩn menu theo role; backend vẫn là nơi xác thực quyền và điều kiện dữ liệu mới nhất.

| Khu vực | Trách nhiệm hiện có |
| --- | --- |
| Guest | Tra cứu phòng, nhiều đêm/nhiều phòng, booking/cọc, gọi dịch vụ theo phòng đang ở, xem lịch sử dịch vụ kể cả sau checkout và hóa đơn; đăng nhập/đăng ký. Guest hủy qua lễ tân, chưa có nút tự hủy dù API có policy cho phép theo điều kiện. |
| Lễ tân | Booking quầy, xác nhận cọc thực nhận, check-in/checkout, tạo đơn nhiều món cho một booking/phòng; xem buồng phòng/báo cáo. Không cập nhật task housekeeping. |
| Thu ngân | Hóa đơn, thu từng đợt/đóng hóa đơn/checkout, thanh toán SO riêng, Reports; không được GET toàn bộ service-orders chỉ để tính KPI. |
| Buồng phòng / dịch vụ | Task dọn phòng theo bước; hàng đợi đơn dịch vụ tiến trạng thái. Bảo trì phòng vẫn chỉ `admin` chính xác. |
| Admin/Manager | Metadata phòng và service catalog ở UI/API, thêm/sửa/ngừng/kích hoạt/xóa chưa dùng với guard. Hạng/ảnh và hero API cũng cho Manager do middleware `role:admin`, nhưng Dashboard panel chỉ kiểm tra `role === 'admin'`; không hứa Manager có panel. |

Quản trị phòng dùng schema hiện có, không migration riêng; hạng/ảnh có POST/PATCH/upload/primary/delete ảnh, không endpoint xóa hạng. Hero có metadata/file, upload/alt text và reset mặc định. Ảnh hạng dùng chung giữa các phòng, tối đa 5 ảnh/hạng; ảnh hạng/hero jpg/jpeg/png/webp tối đa 4096 KB mỗi file, lưu public disk. `DatabaseSeeder` tự nạp 21 ảnh mẫu vào public disk khi hạng chưa có ảnh; endpoint file phục vụ URL hiện hành không đòi `storage:link`.

### Giao diện hiện tại và lịch sử dịch vụ

- Guest danh sách phòng: nút Tìm phòng cùng hàng bộ lọc khi đủ chiều rộng; sắp xếp giá nằm ngoài khung thời gian lưu trú. Thẻ có vùng ảnh/ảnh thay thế đồng đều, mô tả rút gọn, phân cấp số phòng/hạng/giá vừa phải. Thanh chọn phòng chỉ nổi khi đã chọn; vẫn kiểm tra tổng sức chứa và giữ tiêu chí điều hướng.
- Trang chủ: các hạng phòng cuộn ngang, có mũi tên, hỗ trợ bàn phím và thao tác cuộn trên mobile; không đẩy hạng cuối thành một hàng riêng.
- Chi tiết phòng: desktop chia vùng ảnh và thông tin, màn hình hẹp xếp dọc. Ảnh lớn giữ trọn nội dung bằng contain; ảnh nhỏ đổi ảnh đang xem. Bấm ảnh mở dialog phóng lớn, có trước/sau, đếm ảnh, Escape, phím mũi tên, khóa cuộn và trả focus khi đóng. Không có ảnh thì không tạo trình xem ảnh.
- Gọi dịch vụ Guest: danh mục dạng ô nhiều cột theo chiều rộng, ô số lượng gọn; ghi chú, tổng tạm tính và nút gửi tách rõ. Luồng tạo vẫn một SO nhiều món theo booking/phòng, giữ lựa chọn khi API lỗi.
- Trang dịch vụ và lịch sử Guest yêu cầu đăng nhập. Lịch sử đọc `GET /api/bookings/{booking_id}/service-orders`, có kiểm tra sở hữu, gồm đơn đã trả, trả riêng và đã hủy sau checkout; không dựa vào danh sách đơn chưa thanh toán trong invoice preview. Có lịch sử không đồng nghĩa được đặt thêm sau checkout.
- Staff Dashboard đã tách khoảng cách giữa panel quản trị hạng/ảnh và các liên kết vận hành. Tiện nghi chuyển thành checkbox nhãn tiếng Việt; giá trị gửi API vẫn là mảng mã/tên chuỗi. Tiện nghi khác nhập bằng tên thông thường, tách dấu phẩy; tiện nghi cũ ngoài danh sách được giữ thành checkbox, không bị mất khi sửa.
- Bảng quản lý phòng và danh mục dịch vụ căn trái nhóm nút theo cột Thao tác, khoảng cách 8px, tự xuống dòng; lý do khóa nằm bên dưới. Guard, quyền và điều kiện xóa/ngừng giữ nguyên.
- Đã bỏ tên người phụ trách/default tên nhân viên khỏi UI dùng chung, nhãn lỗi kỹ thuật và chữ QR chưa có chức năng. Tên tài khoản thật vẫn lấy từ API; phương thức/trạng thái thanh toán hiển thị tiếng Việt nhưng mã payload không đổi. Chưa có tích hợp thanh toán QR/ngân hàng tự động.

Service catalog khác hàng đợi đơn dịch vụ. Chính sách hiện tại **không migration/snapshot tên hoặc đơn vị**: có bất kỳ order item tham chiếu thì khóa name/unit/delete, kể cả cancelled hoặc lượt ở đã hoàn tất. Giá/category/description/availability vẫn sửa; muốn đổi identity thì ngừng cũ+tạo mới. Nhóm/mô tả là danh mục hiện tại, không phải lịch sử gốc. Ngừng không hủy/ẩn đơn cũ; đơn cũ tiếp tục theo guard trạng thái/thanh toán/checkout. Giá lúc đặt do server lấy và lưu, không tin giá client.

Khôi phục mật khẩu ngoài scope hiện tại: chưa có API; link Guest, trang forgot/reset và script riêng đã gỡ; Staff chưa từng có link này. Không ghi là đang phát triển hoặc chỉ đang báo chưa hỗ trợ trên form. Bảng scaffold `password_reset_tokens` không có nghĩa recovery đã hoạt động. Profile update/reviews vẫn thuộc phạm vi màn hình dự án, chưa có API backend tương ứng; không tự coi đã hoàn thiện hoặc loại khỏi phạm vi.

## Invariants nghiệp vụ và tài chính

- BookingCreationService dùng chung Guest/Staff, khóa phòng theo ID, kiểm tra active/maintenance/xung đột, lưu allocation và giá đêm trong transaction. Ngày lưu trú là `[check_in_date, check_out_date)`, giữ ngày/hạng/số khách qua các màn hình; sức chứa cộng theo phòng khi có `guests` (dữ liệu cũ có thể null). Tìm 4 khách vẫn có thể hiển thị hạng 1–2 khách để ghép nhiều phòng.
- `deposit_amount` là cọc yêu cầu; `deposit_paid_amount` chỉ được tính thực nhận khi có `deposit_received_at` qua `Booking::confirmedDepositAmount()`. Booking confirmed không có nghĩa đã thu tiền. Một đêm không yêu cầu cọc; từ hai đêm mỗi phòng lấy max(30% tiền phòng, giá cơ bản một đêm), cộng theo phòng. Staff xác nhận thủ công; Guest chỉ có hướng dẫn demo, chưa tích hợp ngân hàng/webhook.
- Giá cuối tuần +15% vào thứ Sáu/thứ Bảy; quy tắc ngày/cọc ở ReservationPricing. Hủy pending/confirmed theo mốc 48h/24h tại Asia/Ho_Chi_Minh (100%/50%/0% cọc xác nhận). Số hoàn dự kiến không chứng minh giao dịch hoàn tiền thật.
- Check-in yêu cầu cọc đủ khi cần và mọi phòng active/available. Checkout chung qua BookingLifecycleService yêu cầu hóa đơn hợp lệ trả đủ, không đơn dịch vụ đang xử lý hoặc đơn riêng chưa trả; transaction đóng hóa đơn, checkout, giải phóng room_nights, chuyển phòng dirty và tạo task từng phòng. Task pending → in_progress → done đưa riêng phòng đó về available, có event/người cập nhật.
- Một invoice/booking (unique). Invoice items lưu chi tiết đêm/dịch vụ/phụ thu/giảm trừ. Tiền phòng ưu tiên snapshot allocation/đêm, có fallback dữ liệu cũ; VAT 8%, phụ thu checkout theo mốc 12:30/15:00/18:00 (0%/30%/50%/100%). Hóa đơn đã đóng/hủy không tính lại; tổng tính lại không được thấp hơn khoản đã thu. Payment hóa đơn dùng transaction_code bắt buộc để nhận diện gửi lại, không được vượt số dư.
- Service order có nhiều items nhưng gắn một booking/phòng; tạo đơn yêu cầu đang ở, kiểm tra available dưới khóa Service và lấy giá server. Món mất/ngừng trả 422 và rollback cả đơn nhiều món. Delivered/cancelled là trạng thái kết thúc của cập nhật thông thường; điều chỉnh sau giao là endpoint Admin/Manager riêng, có lý do/audit và guard hóa đơn/thanh toán. Form chặn submit lặp khi đang gửi, API tạo SO chưa có idempotency cho mất response rồi retry.
- Đổi catalog không sửa unit_price/amount/item, tổng SO, invoice, payment hay thuế cũ. Identity không có snapshot nên khóa sau dùng; không tự backfill lịch sử bằng tên hiện tại.

### Quản trị phòng và bảo toàn lịch sử

`RoomManagementRules` trả flags và reasons cho định danh/tầng/giá/ngừng/xóa. Phòng có lịch sử booking legacy, booking_rooms, room_nights, SO, invoice_items, task/event (trực tiếp hoặc qua quan hệ) khóa đổi số/hạng và Xóa, kể cả cancelled/checked_out/released/done. Xóa chỉ một Room chưa dùng, active hoặc inactive và không occupied; không dùng FK cascade/nullOnDelete để dọn lịch sử, không đổi hạng/ảnh chung.

Đổi tầng bị chặn khi occupied hoặc còn pending/confirmed/checked_in chưa xử lý, kể cả quá ngày/tương lai. Ngừng hoạt động còn bị chặn bởi housekeeping pending/in_progress. Lịch sử đã hoàn tất/hủy tự nó không cản ngừng. `is_active` độc lập trạng thái vận hành; kích hoạt lại không tự đặt dirty/maintenance thành available, không tự hủy/chuyển booking. GET inventory vẫn có inactive, picker bán phòng và backend tạo/check-in kiểm tra riêng.

Đổi giá phòng và sync hạng dùng cùng guard: chặn booking thiếu snapshot hoặc còn fallback giá Room, không tự backfill. Đủ snapshot mới cho giá đặt mới thay đổi, không ghi lại booking/đêm/cọc/invoice/items/payment. Guard xem cả booking liên quan và không chỉ dựa invoice paid/closed. Sync khi `sync_room_prices=true` **và có `base_price`**, khóa hạng rồi phòng theo ID, kiểm tra mọi phòng có giá khác trước ghi; một phòng unsafe trả 409 và rollback cả name/base_price hạng cùng mọi giá phòng. Không sync thì đổi base_price không đổi giá riêng của phòng; đổi tên hạng có cập nhật trường tên tương thích trên Room.

Form tạo phòng chỉ gợi ý giá khi ô trống; đổi hạng giữ giá tự nhập/giá đang sửa. Nút Dùng giá hạng là chủ động. Capabilities từ list không thay revalidation sau khóa khi PATCH/DELETE; xử lý list cũ bằng lỗi và tải lại. SQLite tests chỉ xác nhận logic, lock intent/thứ tự tuần tự/callback mô phỏng, chưa chứng minh simultaneous row locks trên MySQL/SQL Server.

### Ba nghĩa số tiền cần phân biệt

| Chỉ số | Phạm vi và công thức |
| --- | --- |
| Chi tiết hóa đơn | Trước cọc = total_amount + deposit_deducted; sau cọc = total_amount; đã trả sau cọc = SUM payment success; còn phải thu = max(0, total_amount − đã trả); tổng thu theo hóa đơn = snapshot cọc + đã trả. Không suy khoản thu từ cờ paid/closed. |
| KPI Billing | Payment invoice success của invoice không cancelled + snapshot deposit_deducted một lần/booking (lấy lớn nhất nếu trùng invoice). Gồm cả thu một phần; không SO trả riêng, không bắt buộc booking checked_out. |
| Reports completed stay receipts | **ALL TIME**, chỉ checked_out có invoice paid/closed_at và đủ chứng từ khớp. Cọc xác nhận một lần + successful invoice payments + successful separate SO payments, không nhân theo phòng/món hoặc cộng lại total. |

Reports loại toàn bộ booking thiếu/lệch khỏi verified_total/breakdown và đếm unique reconciliation_bookings_count. `complete=false` hiển thị Đã xác minh · Chưa đầy đủ, số lượt cần đối soát; lỗi API xóa số cũ, không fallback tổng hóa đơn. Không có lọc kỳ, danh sách lỗi chi tiết hoặc công cụ sửa/đối soát chứng từ. Cả KPI Billing lẫn Reports đều không phải số dư phải thu. Chi tiết response tại [API.md](API.md).

## Tóm tắt schema thực thi

Đối chiếu đầy đủ [database/migrations](HotelReservation/backend/database/migrations), không coi bảng dưới là bản thay thế schema:

| Nhóm | Bảng/cột và quan hệ chính |
| --- | --- |
| Auth | users (role/status/phone/last_login_at), roles, personal_access_tokens, audit_logs; cache/jobs/sessions và password_reset_tokens là scaffold. |
| Inventory | rooms: room_number unique, room_type_id nullable + room_type tương thích, floor, decimal(12,2) price_per_night, status, is_active; room_types: name unique, base_price, max_guests, bed/area/amenities/description; room_rates unique (room_type_id, stay_date). |
| Lưu trú | bookings có room_id legacy nullable/user_id, thông tin khách/ngày/guests/notes, total_room_amount, deposit_amount/paid_amount/received_at và status; booking_rooms unique booking+room, snapshot giá/ngày/tổng/status; room_nights unique room+stay_date và allocation+stay_date, rate_applied/rate/price/status. |
| Dịch vụ | services: name/category/price/unit/description/is_available; service_orders: booking/room/allocation, charge_to_room/is_paid/status/total; service_order_items: service_id, quantity, price_at_order/subtotal và unit_price/amount. Chưa có snapshot tên/đơn vị. |
| Tài chính | invoices unique booking_id, charges/deposit_deducted/tax/total, issued_at/paid_at/closed_at/quoted_checkout_at; invoice_items có room/allocation, type/description/reference/quantity/price/amount; payments gắn invoice hoặc SO, method/status/amount/transaction_code unique khi có giá trị. |
| Buồng phòng | housekeeping_tasks gắn Room, booking/assigned_to nullable, type/status/schedule/completion; housekeeping_events gắn task/actor, bước chuyển và ghi chú. |
| Nội dung | room_type_images (path, alt_text, sort_order, is_primary), site_settings (key/value/meta); reviews/notifications có schema nhưng không có nghĩa mọi màn hình đã có API. |

Migration 27/11 thêm cọc thực nhận có backfill có điều kiện; migration unique transaction_code dừng/xuất đối soát nếu trùng. `migrate` không đồng nghĩa không thay dữ liệu. Hai command liệt kê đối soát và cách nâng cấp có ở [README.md](README.md). Quản trị phòng/catalog tận dụng schema hiện có, không thêm migration cho hai chức năng này.

DatabaseSeeder hiện có **10 phòng** `101/102/103/201/202/203/301/302/401/402`, 5 hạng (kèm 21 ảnh mẫu trong `database/seeders/assets/room-types/`) và dữ liệu vận hành mẫu. Runtime có thể đã thay đổi. Seed không phải lệnh thống kê và không được chạy lại chỉ để kiểm kê/khôi phục tài khoản.

## Bản đồ source để tiếp tục phát triển

Các đường dẫn dưới tương đối với repo; endpoint chi tiết chỉ duy trì trong API.md.

| Phần | Source chính |
| --- | --- |
| Route/quyền | [api.php](HotelReservation/backend/routes/api.php), [middleware](HotelReservation/backend/app/Http/Middleware), [policies](HotelReservation/backend/app/Policies), [bootstrap](HotelReservation/backend/bootstrap/app.php), [provider](HotelReservation/backend/app/Providers/AppServiceProvider.php). |
| Booking/giá/lifecycle | [Controllers/Api](HotelReservation/backend/app/Http/Controllers/Api), [services](HotelReservation/backend/app/Services), [models](HotelReservation/backend/app/Models). ReservationController và StaffBookingController gọi chung BookingCreationService/BookingLifecycleService. |
| Quản trị | StaffRoomController + RoomManagementRules; ServiceController + ServiceOrderController; RoomTypeController và SiteSettingController trong thư mục Controllers/Api trên. |
| Guest | [guest-config.js](HotelReservation/frontend/guest/assets/js/guest-config.js), [guest-api.js](HotelReservation/frontend/guest/assets/js/guest-api.js), guest-session.js/guest-reservations.js/guest-app.js/home-catalog.js trong cùng thư mục; [pages](HotelReservation/frontend/guest/pages). |
| Staff | [api.js](HotelReservation/frontend/staff/js/api.js): transport/session/role allowlist/wrappers; [main.js](HotelReservation/frontend/staff/js/main.js)/[admin-room-types.js](HotelReservation/frontend/staff/js/admin-room-types.js), [rooms.js](HotelReservation/frontend/staff/js/rooms.js), [service-catalog.js](HotelReservation/frontend/staff/js/service-catalog.js), [reports.js](HotelReservation/frontend/staff/js/reports.js), [billing.js](HotelReservation/frontend/staff/js/billing.js). |
| Dữ liệu/cài đặt | [migrations](HotelReservation/backend/database/migrations), [seeders](HotelReservation/backend/database/seeders), [setup.bat](HotelReservation/backend/setup.bat). |
| Test/CI | [phpunit.xml](HotelReservation/backend/phpunit.xml), [tests/Api](HotelReservation/backend/tests/Api), [Guest tests](HotelReservation/frontend/guest/tests), [Staff tests](HotelReservation/frontend/staff/tests), [workflow](.github/workflows/laravel-tests.yml); hướng dẫn đúng thư mục/env ở README. |

## Nghiệm thu, kết quả được báo cáo và phần chưa kiểm chứng

Các mốc nghiệm thu phải được phân biệt:

- **30/11 — lần nghiệm thu trước:** người dùng xác nhận 5 luồng cốt lõi và các kiểm thử bổ sung theo báo cáo đã đạt. Quản lý phòng được xác nhận mở/tạo, giữ giá riêng/Dùng giá hạng, validation, ngừng/kích hoạt phòng chưa ràng buộc; không suy ra mọi tình huống lịch sử/guard giá/sync/xóa đã được thử.
- **01/12 — các chỉnh giao diện gần đây:** người dùng đã xem qua checkbox tiện nghi và bố trí nhóm nút vừa sửa. Đây không phải xác nhận toàn bộ các luồng đã được kiểm thử lại sau mọi thay đổi.
- **01/12 — đợt kiểm thử lại toàn bộ, Đợt 1 đã đạt theo người dùng:** đăng ký hợp lệ, validation email/mật khẩu, đăng nhập đúng/sai, đăng xuất và tải lại, menu đúng vai trò Staff, yêu cầu đăng nhập khi vào Staff trực tiếp, chặn vai trò không đủ quyền ở Quản lý phòng/Danh mục dịch vụ, menu mobile/điều hướng và gỡ liên kết quên mật khẩu. Người dùng chấp nhận trang dịch vụ Guest yêu cầu đăng nhập. Các đợt 2–8 của lần kiểm thử lại đang chờ báo cáo; chưa chốt hoàn thành phiên bản cuối.

Kết quả tự động dưới đây gồm lịch sử theo từng bản sửa và lần chạy đầy đủ tại local trước push ngày 01/12. Không coi kết quả của phiên bản cũ là kiểm chứng cho phiên bản mới:

| Phạm vi | Kết quả đã ghi nhận | Giới hạn |
| --- | --- | --- |
| CI trên `main` commit `92eb8d1` (Run `#46866606315`) | Backend 188 tests / 2.336 assertions (độ phủ dòng **89,7%**); Guest 38/38; Staff 28/28; Playwright API E2E 2/2 → **256/256 PASS** | Browser tests Guest/Staff dùng API mock; Playwright API chạy trên SQLite cô lập. |
| Local trước push ngày 01/12 | Backend 188 tests / 2.336 assertions và frontend Guest+Staff 66/66 đạt | Chạy trước khi merge tài liệu/CI từ remote; merge không đổi mã ứng dụng/test. Browser test dùng API mock, không thay nghiệm thu demo. |
| Worker trước các thay đổi local gần đây | Backend 185 tests / 2.290 assertions; frontend 57/57 | Kết quả bàn giao cũ, không dùng làm số test hiện tại. |
| CI của PR #44, run `46541573808` | Backend 185 / 2.290, coverage 89,7%; Guest 30, Staff 27; API Playwright 2 đạt | Bản integration đã push có sửa workflow; không gồm toàn bộ thay đổi local sau đó. Không phải lần kiểm tra lại CI trong task docs này. |
| Backend sau bổ sung lịch sử dịch vụ Guest | 188 tests / 2.336 assertions đạt | SQLite memory; có test sở hữu/quyền và luồng dịch vụ/checkout, không phải browser nối backend demo. |
| Frontend sau chỉnh nội dung UI | 64/64 đạt | Trước các bổ sung gallery và checkbox tiện nghi sau đó. |
| Guest sau chỉnh gallery | 38/38 đạt | Nhóm test Guest riêng; browser dùng HTTP assets thật/API mock. |
| Staff sau checkbox tiện nghi | 28/28 đạt | Nhóm test Staff riêng; có chọn/lưu/giữ dữ liệu khi lỗi và mobile. |
| Quản lý phòng + danh mục dịch vụ sau căn nút | 6/6 browser tests đạt | Có kiểm tra căn trái/khoảng cách, thao tác và mobile; API giả lập. |

Không cộng các hàng lịch sử thành một tổng test. Lần chạy full mới nhất là hàng Local trước push ngày 01/12. Test tự động và lần xem giao diện không thay thế nghiệm thu nghiệp vụ cuối cùng.

**Đồng bộ trước push:** đã merge lịch sử `origin/HotelUpdate` vào nhánh local, giữ tài liệu nhóm/Docker và workflow integration đã sửa: npm ci, cài Chromium và export TEMP trước frontend tests. Xung đột API.md/README Guest được giải quyết bằng contract hiện tại, giữ phần hướng dẫn tham khảo bổ sung. CI đạt của PR #44 là bằng chứng cho commit cũ; commit mới cần kết quả CI riêng. Merge không thay mã ứng dụng, test, database demo hoặc ảnh upload.

Chưa kiểm chứng E2E tự động liên tục browser→Laravel trên mã cuối, simultaneous nhiều connection/row locks MySQL/SQL Server, deadlock/timeout thực, tải lớn, browser khác, Google Fonts ngoài mạng/screen reader thực, audit legacy độc lập, clean install/deploy. Danh sách quản trị và Reports còn tải dữ liệu vào bộ nhớ, chưa phân trang/tối ưu cho dữ liệu lớn. Các việc UI nêu trên đã triển khai, nhưng toàn bộ desktop/mobile và nghiệp vụ vẫn cần nghiệm thu lại theo kế hoạch; không còn ghi chúng là chưa triển khai.

## Nhật ký và phân công lịch sử

Phân công gốc: Khanh — database/migration/auth/quyền; Muội — reservation backend; Khang — dịch vụ/hóa đơn/thanh toán; Lễ — test/CI; Kiêng — Guest frontend; Duy — Staff frontend. Đây là ghi nhận đóng góp, không phải quyền sở hữu độc quyền hoặc chứng nhận hoàn thiện hiện tại.

- **Nhật ký module ban đầu (không có ngày đầy đủ):** từng báo “hoàn thành 100%” cho reservation/Guest/dịch vụ, 30 phòng mẫu và bộ backend 45 tests/284 assertions. Đó là claim lịch sử của tác giả, không phải guarantee snapshot này. Source hiện có 10 phòng seed; controller reservation nằm trong `app/Http/Controllers/Api/ReservationController.php`. Navy/slate/Roboto thuộc mô tả giao diện cũ.
- **23/11/2026 — báo cáo Staff integration:** xác thực, booking nhiều phòng, cọc, dịch vụ theo phòng, checkout một hóa đơn và dọn từng phòng; báo cáo Laravel 49 tests/294 assertions. Luồng thử Windows dùng phòng **901/902**, hóa đơn 1.171.800đ và task dọn riêng: đó là dữ liệu thử tại thời điểm này, không phải phòng seed hiện tại. Hướng merge nhánh cũ chỉ có ý nghĩa lịch sử, không phải lệnh Git hiện hành.
- **27–29/11 — thay đổi được phản ánh trong source:** đối soát cọc/mã giao dịch, snapshot cọc thực nhận và quoted checkout, site settings/ảnh hạng, guests/sức chứa. Không suy việc migration tồn tại thành clean install/deploy đã đạt.
- **30/11 — báo cáo triển khai/review:** sửa dialog hủy Staff, tạo SO nhiều món, Reports tiền thu đã xác minh, trình bày hóa đơn/KPI và UI thu gọn; người dùng sau đó xác nhận 5 luồng cùng kiểm thử bổ sung theo báo cáo. Quản trị phòng rồi Xóa/lý do được triển khai/review; chỉ bốn nhóm thao tác phòng nêu trên có xác nhận nghiệm thu.
- **01/12 — báo cáo triển khai/review:** catalog theo phương án không migration, lý do khóa tại dòng/form và gỡ recovery chưa hoạt động; các kết quả test có phạm vi/thời điểm riêng như bảng README, các chức năng mới còn chờ người dùng nghiệm thu.
- **02–03/12 — đồng bộ hồ sơ nộp cuối kỳ trên `main` (`v1.0.2`):** hợp nhất PR #46 (`92eb8d1`), sửa ổn định test browser `room-gallery.browser.test.cjs` (`487351e`), đồng bộ đầy đủ 5 tệp hồ sơ cuối kỳ mới nhất trong `docs/` (`52400078_52400263_52400275_52400277_52400286_52400290.pdf` 115 trang, `SRS_NhomCopyPaste.pdf` 59 trang bản hoàn chỉnh, `SDDD_NhomCopyPaste.pdf`, `PCL_NhomCopyPaste.pdf`, `PCL_NhomCopyPaste.xlsx`), cập nhật `README.md`, `docs/DEMO_SCRIPT.md` và `docs/openapi-spec.yaml` cùng link Video Demo YouTube mới (<https://youtu.be/AAl8QxCA4rU?si=tt0ZZgy8AMF5_PSn>), xác minh CI xanh `256/256 PASS` (độ phủ dòng `89,7%`).

**Trạng thái bàn giao:** Hồ sơ tài liệu cuối kỳ và mã nguồn trên nhánh `main` đã được đồng bộ, sẵn sàng kiểm tra CI và tạo Release cuối cùng. Checklist tự kiểm tra công khai nằm trong [API.md](API.md#tu-kiem-tra-quan-tri).
