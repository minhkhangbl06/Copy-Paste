# Hotel Reservation & Guest Service Management Platform

Đồ án nhóm môn **Công nghệ Phần mềm** — Khoa Công nghệ Thông tin, **Trường Đại học Tôn Đức Thắng (TDTU)**.

- **Giảng viên hướng dẫn:** ThS. NCS. Võ Thị Kim Anh
- **Nhóm thực hiện:** Nhóm **Copy-Paste**
- **Video Demo hệ thống (YouTube):** <https://youtu.be/dCHreLVBamQ?si=kb2Yy2ca1xmZIJgz>

Hệ thống gồm **Laravel 12 REST API** (61 tuyến API) và hai giao diện **Guest Portal / Staff Portal** viết bằng HTML, CSS, JavaScript thuần. Guest tìm phòng trống, đặt nhiều phòng/nhiều đêm và gọi dịch vụ theo phòng đang lưu trú; Staff xử lý đặt phòng, xác nhận cọc, check-in/check-out, dịch vụ, hóa đơn hợp nhất (VAT 8%), buồng phòng và báo cáo doanh thu.

## Thành viên nhóm Copy-Paste

| STT | Họ và tên | MSSV | Phụ trách chính |
| --- | --- | --- | --- |
| 1 | Tống Phước Kiêng | `52400078` | Guest Portal Frontend & Tài liệu hướng dẫn Guest |
| 2 | Phạm Quang Duy | `52400263` | Staff Portal Frontend & Nghiệp vụ quầy/vận hành |
| 3 | Phùng Sơn Minh Khang | `52400275` | Backend Dịch vụ, Hóa đơn, Thanh toán & Báo cáo |
| 4 | Lâm Kim Khanh | `52400277` | Cơ sở dữ liệu, Migrations, Xác thực & Phân quyền RBAC |
| 5 | Nguyễn Trọng Lễ | `52400286` | Kiểm thử tự động (PHPUnit / JS / Playwright) & GitHub Actions CI/CD |
| 6 | Trịnh Thị Tiểu Muội | `52400290` | Phân tích yêu cầu & Backend Đặt phòng (Reservation) |

## Hồ sơ nộp bài cuối kỳ (`docs/`)

| Tài liệu | Tệp trong repository | Nội dung chính |
| --- | --- | --- |
| **Báo cáo cuối kỳ đầy đủ** | [52400078_52400263_52400275_52400277_52400286_52400290.pdf](docs/52400078_52400263_52400275_52400277_52400286_52400290.pdf) | Báo cáo đồ án hoàn chỉnh (7 chương, 115 trang) |
| **Tài liệu SRS** | [SRS_NhomCopyPaste.pdf](docs/SRS_NhomCopyPaste.pdf) | Đặc tả yêu cầu phần mềm đầy đủ (4 chương, 59 trang: FR-01→FR-09, BR-01→BR-06, NFR ISO/IEC 25010, 9 đặc tả Use Case, mô hình hóa UML 2.5 & so sánh nền tảng thiết kế) |
| **Tài liệu SDDD** | [SDDD_NhomCopyPaste.pdf](docs/SDDD_NhomCopyPaste.pdf) | Thiết kế 3 tầng GUI/BUS/DAL/DTO, ánh xạ 1:1 Sequence ↔ Class Diagram, SQL tham số hóa & Transaction |
| **Bảng PCL (PDF)** | [PCL_NhomCopyPaste.pdf](docs/PCL_NhomCopyPaste.pdf) | Danh sách kiểm thử đơn vị & tính năng (188 PHPUnit tests phân loại 100% N/B/A + minh chứng CI xanh) |
| **Bảng PCL (Excel)** | [PCL_NhomCopyPaste.xlsx](docs/PCL_NhomCopyPaste.xlsx) | Bảng tính tổng hợp PCL kèm công thức đếm tự động và ảnh minh chứng GitHub Actions |
| **Video Demo chức năng** | [YouTube Demo (< 5 phút)](https://youtu.be/dCHreLVBamQ?si=kb2Yy2ca1xmZIJgz) | Trình diễn luồng đặt phòng, xác nhận cọc, check-in, dịch vụ, checkout và buồng phòng |

## Công nghệ và yêu cầu

- **Backend:** PHP 8.2+, Composer, Laravel 12, Laravel Sanctum.
- **Database local mặc định:** SQLite; PHP cần bật `pdo_sqlite` và `sqlite3`.
- **Frontend:** HTML/CSS/JavaScript thuần, phục vụ bằng HTTP server hoặc VS Code Live Server.
- **Kiểm thử frontend:** Node.js/npm, Playwright và Chromium.

Guest/Staff không cần chạy `npm run dev` hoặc build Vite để sử dụng các trang HTML hiện có. Node/npm dùng cho các bộ kiểm thử JavaScript/Playwright.

## Cấu trúc mã nguồn

```text
Copy-Paste/                         # Thư mục gốc repository (tên có thể khác khi clone)
├── .github/workflows/              # GitHub Actions CI/CD (8 giai đoạn)
├── docs/                           # Hồ sơ nộp bài, OpenAPI, kịch bản demo & sơ đồ UML
│   ├── 52400078_52400263_52400275_52400277_52400286_52400290.pdf
│   ├── SRS_NhomCopyPaste.pdf
│   ├── SDDD_NhomCopyPaste.pdf
│   ├── PCL_NhomCopyPaste.pdf
│   ├── PCL_NhomCopyPaste.xlsx
│   ├── openapi-spec.yaml           # Đặc tả OpenAPI 3.1
│   ├── DEMO_SCRIPT.md              # Kịch bản trình diễn 10 bước
│   └── FRONTEND_GUIDE.md           # Hướng dẫn kỹ thuật Guest Portal
├── HotelReservation/
│   ├── backend/                    # Laravel API
│   │   ├── app/
│   │   │   ├── Console/            # Lệnh đối soát dữ liệu
│   │   │   ├── Http/               # Controllers, middleware
│   │   │   ├── Models/
│   │   │   ├── Policies/
│   │   │   └── Services/           # Booking, vòng đời lưu trú, giá, hóa đơn, guard phòng
│   │   ├── bootstrap/
│   │   ├── config/
│   │   ├── database/
│   │   │   ├── migrations/         # Schema thực thi chính thức
│   │   │   └── seeders/            # Tài khoản và dữ liệu mẫu
│   │   ├── public/
│   │   ├── resources/
│   │   ├── routes/api.php          # Endpoint REST API
│   │   ├── storage/                # File upload, log, cache tại máy
│   │   ├── tests/
│   │   │   ├── Feature/
│   │   │   ├── Unit/
│   │   │   └── Api/                # Playwright API tests
│   │   ├── .env.example
│   │   ├── artisan
│   │   ├── composer.json
│   │   ├── phpunit.xml
│   │   ├── setup.bat               # Cài dependency và migrate, không seed
│   │   └── reset-demo.bat          # Reset DB demo, có xác nhận
│   ├── frontend/
│   │   ├── guest/
│   │   │   ├── assets/             # CSS, JS, ảnh Guest; cấu hình guest-config.js
│   │   │   ├── auth/               # Đăng nhập, đăng ký
│   │   │   ├── components/
│   │   │   ├── css/ và js/         # Các tài nguyên bổ sung hiện có
│   │   │   ├── pages/              # Phòng, booking, dịch vụ, hóa đơn, hồ sơ
│   │   │   ├── tests/
│   │   │   └── index.html
│   │   └── staff/
│   │       ├── css/, js/, tests/
│   │       ├── index.html          # Dashboard; quản trị hạng phòng và ảnh
│   │       ├── login.html
│   │       ├── bookings.html
│   │       ├── checkin.html
│   │       ├── housekeeping.html
│   │       ├── services.html       # Xử lý đơn dịch vụ
│   │       ├── service-catalog.html # Quản lý danh mục dịch vụ
│   │       ├── rooms.html          # Quản lý phòng cụ thể
│   │       ├── billing.html
│   │       └── reports.html
│   ├── design-system/copy-paste-hotel/ # Tokens CSS/JSON và hướng dẫn thiết kế
│   └── README.md
├── API.md                          # Endpoint, quyền, quy tắc và checklist
├── PROJECT_CONTEXT.md              # Kiến trúc và nhật ký dự án
├── hotel_database_sqlserver.sql    # Schema SQL Server (SSMS) đồng bộ với migrations
├── erd_done.drawio                 # Nguồn sơ đồ ERD (draw.io) đồng bộ với migrations
├── erd_done.drawio.png             # Ảnh sơ đồ ERD đồng bộ với migrations
└── README.md
```

Cây trên liệt kê các phần chính, không bao gồm toàn bộ file. `vendor/`, `node_modules/`, `.env`, database local và ảnh upload là dữ liệu/dependency tại máy, không phải mã cần đưa lên Git. Migrations Laravel là nguồn schema thực thi chính thức; `hotel_database_sqlserver.sql` và `erd_done.drawio` đã được đồng bộ theo migrations để phục vụ tài liệu và tham khảo trên SQL Server.

## Chạy dự án đã cài đặt

Nếu máy đã có dependency, `.env` và database đang sử dụng, chỉ cần bật backend và frontend. **Không cần chạy lại setup, seed hoặc reset mỗi lần mở dự án.**

### Terminal 1 — Backend

Mở terminal tại thư mục gốc repository:

```powershell
cd HotelReservation/backend
php artisan serve --host=127.0.0.1 --port=8000
```

Giữ terminal này chạy. API ở `http://127.0.0.1:8000/api`.

### Frontend — chọn một trong hai cách

**Cách 1: VS Code Live Server.** Mở file `HotelReservation/frontend/guest/index.html` hoặc `HotelReservation/frontend/staff/login.html`, chọn **Open with Live Server**. Đường dẫn phụ thuộc thư mục workspace/server root:

| Server root | Guest | Staff |
| --- | --- | --- |
| `HotelReservation/frontend` | `/guest/index.html` | `/staff/login.html` |
| Gốc repository | `/HotelReservation/frontend/guest/index.html` | `/HotelReservation/frontend/staff/login.html` |

Giữ phần host/cổng mà Live Server mở, ví dụ `127.0.0.1:5500` hoặc `127.0.0.1:5501`.

**Cách 2: PHP HTTP server.** Mở terminal thứ hai tại gốc repository:

```powershell
php -S 127.0.0.1:5500 -t HotelReservation/frontend
```

Sau đó truy cập:

- Guest: <http://127.0.0.1:5500/guest/index.html>
- Staff: <http://127.0.0.1:5500/staff/login.html>

Không mở trang bằng `file://`. Nếu cổng 5500 bận, có thể đổi thành 5501 và dùng cổng đó trên trình duyệt. Cổng frontend độc lập với API 8000.

Cấu hình địa chỉ API dùng chung tại:

- Guest: [guest-config.js](HotelReservation/frontend/guest/assets/js/guest-config.js), biến `window.GUEST_API_BASE_URL`.
- Staff: [config.js](HotelReservation/frontend/staff/js/config.js), biến `window.STAFF_API_BASE_URL`.

Cả hai mặc định là `http://127.0.0.1:8000/api`. Chỉ sửa khi địa chỉ backend thay đổi, không cần sửa khi riêng cổng frontend đổi.

## Cài đặt lần đầu trên Windows

Các lệnh dưới chạy bằng PowerShell, bắt đầu từ gốc repository. Chuẩn bị PHP, Composer trước.

```powershell
cd HotelReservation/backend
.\setup.bat
```

Script tự chuyển vào thư mục backend, tạo `.env` nếu chưa có, chạy `composer install`, tạo APP_KEY cho môi trường mới, tạo file SQLite nếu thiếu và chạy `php artisan migrate --force`. Script **không nạp dữ liệu mẫu**, không khởi động server. `.env` có sẵn và APP_KEY được giữ nguyên.

Mặc định `.env.example` chọn SQLite. Nếu dùng DB khác, chuẩn bị `.env` và kiểm tra DB đích trước khi chạy setup/migration. Nếu script báo lỗi, xử lý lỗi trước khi tiếp tục.

**Chỉ với database demo mới:** sau khi setup thành công, nạp tài khoản/phòng/dịch vụ mẫu:

```powershell
php artisan db:seed
```

Sau đó bật backend/frontend theo mục phía trên. Không chạy lại seed trên database đang dùng để khôi phục tài khoản: seeder có thể cập nhật dữ liệu hiện có.

### Khi cập nhật mã có migration mới

Sao lưu database và ảnh upload trước, giữ `.env`/APP_KEY đang dùng. Từ backend:

```powershell
composer install
php artisan migrate
```

`migrate` khác reset, nhưng một số migration vẫn thay đổi dữ liệu: khởi tạo cọc thực nhận cho booking đã xác nhận thu cọc, hoặc dừng nâng cấp khi mã giao dịch bị trùng. Xem chi tiết ở [API.md](API.md) và các migration trước khi nâng cấp database đang có dữ liệu.

**Reset demo là thao tác riêng:** `.\reset-demo.bat` hoặc `php artisan migrate:fresh --seed` sẽ xóa các bảng và dữ liệu trong DB đích. Chỉ dùng khi chủ động muốn làm lại database demo; không dùng để khởi chạy thường ngày hoặc cập nhật schema. Database và ảnh upload không nằm trong bản sao mã GitHub, cần sao lưu riêng.

## Tài khoản mẫu

Sau khi chạy `DatabaseSeeder`, các tài khoản sau dùng mật khẩu **`Password@123`**:

| Vai trò | Email |
| --- | --- |
| Guest 1 | `guest@hotel.example.test` |
| Guest 2 | `guest2@hotel.example.test` |
| Lễ tân | `receptionist@hotel.example.test` |
| Thu ngân | `billing@hotel.example.test` |
| Nhân viên dịch vụ | `service@hotel.example.test` |
| Buồng phòng | `housekeeping@hotel.example.test` |
| Admin | `admin@hotel.example.test` |

Có thêm `admin@hotel.com` với mật khẩu `password`. Tên hiển thị “Admin/Manager” của Admin không có nghĩa là hai vai trò: tài khoản mẫu đó có role `admin`; seeder hiện không tạo Manager riêng.

Seed khai báo 10 phòng `101, 102, 103, 201, 202, 203, 301, 302, 401, 402`, 5 hạng phòng, bộ 21 ảnh mẫu cho 5 hạng (nạp tự động từ `database/seeders/assets/room-types/` khi hạng chưa có ảnh) và dữ liệu nghiệp vụ mẫu. Database đang dùng có thể khác seed; Admin vẫn có thể thêm/đổi/xóa ảnh tại Dashboard, bộ ảnh dùng chung cho các phòng cùng hạng.

## Các chức năng hiện có

- **Guest:** tìm phòng theo ngày/hạng, chọn nhiều phòng theo sức chứa, đặt nhiều đêm, xem cọc và hướng dẫn demo, xem booking/hóa đơn, gọi dịch vụ.
- **Staff:** xác nhận cọc thủ công, check-in, gọi nhiều món trong một đơn theo phòng, xử lý dịch vụ, thu từng phần/tất toán, checkout và dọn phòng.
- **Quản lý phòng:** thêm/sửa, tìm/lọc, ngừng/kích hoạt và xóa phòng chưa sử dụng. Lịch sử liên quan được bảo vệ; đổi giá chỉ áp dụng cho lần đặt mới theo các guard hiện có.
- **Danh mục dịch vụ:** thêm/sửa, ngừng/kích hoạt, xóa dịch vụ chưa dùng. Tên/đơn vị bị khóa khi có lịch sử; giá đơn cũ giữ nguyên khi đổi giá danh mục.
- **Dashboard Admin:** quản lý hạng phòng, ảnh đại diện/bộ ảnh theo hạng và ảnh giới thiệu trang chủ. Manager chưa có các panel này trên UI; middleware API hiện có cơ chế kế thừa quyền Admin.
- **Báo cáo:** tiền thu toàn thời gian từ lượt lưu trú đã hoàn tất, gồm cọc xác nhận, thanh toán hóa đơn và dịch vụ trả riêng. Lượt thiếu/lệch chứng từ được đánh dấu cần đối soát.

Danh sách endpoint, quyền và quy tắc chi tiết xem [API.md](API.md). `services.html` xử lý **đơn dịch vụ**, còn `service-catalog.html` quản lý **các món/dịch vụ trong danh mục**.

## Kiểm thử

### Backend — PHPUnit

Từ gốc repository:

```powershell
cd HotelReservation/backend
php artisan test --compact
```

`phpunit.xml` cấu hình SQLite `:memory:` và môi trường testing. Không dùng cấu hình cache/env trỏ về database demo khi chạy test.

### Frontend — Node và Chromium

Từ gốc repository, cài dependency và Chromium một lần:

```powershell
npm --prefix HotelReservation/backend/tests/Api ci
Push-Location HotelReservation/backend/tests/Api
npx playwright install chromium
Pop-Location
```

Sau đó chạy toàn bộ test Guest/Staff:

```powershell
if (-not $env:TEMP) { $env:TEMP = [System.IO.Path]::GetTempPath() }
node --test HotelReservation/frontend/guest/tests/*.test.cjs HotelReservation/frontend/staff/tests/*.test.cjs
```

Một số test mở Chromium với API mock; chúng không chứng minh browser nối Laravel thật. Test ảnh hiện dùng biến `TEMP`; trên Linux cần đặt biến này tới thư mục tạm. `PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` là tùy chọn nếu cần dùng Chromium đã cài tại máy, không đưa đường dẫn cá nhân vào repo.

### Playwright API với Laravel thật

Bộ test ở `backend/tests/Api` chạy server riêng cổng **8081**. Chạy trong terminal PowerShell riêng, từ gốc repo, dùng database tạm:

```powershell
cd HotelReservation/backend
$apiTestDb = Join-Path ([System.IO.Path]::GetTempPath()) ("hotel-api-" + [guid]::NewGuid().ToString('N') + '.sqlite')
New-Item -ItemType File -Path $apiTestDb | Out-Null
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = $apiTestDb
$env:DB_URL = ''
php artisan migrate --seed --force
if ($LASTEXITCODE -ne 0) { throw 'Test database migration failed' }
npm --prefix tests/Api ci
npm --prefix tests/Api test
```

Chuẩn bị Composer dependencies và `.env`/APP_KEY trước; không dùng config cache trỏ DB khác. Đóng terminal test sau khi xong để không giữ biến DB cho lần thao tác tiếp theo. Không chạy migration/seed của test trên DB demo.

## Trạng thái kiểm thử và giới hạn

- **Kết quả GitHub Actions CI gần nhất trên nhánh `main` (commit `92eb8d1`, Run `#46866606315`):** **256/256 ca kiểm thử PASS** gồm:
  - Backend PHPUnit: **188 tests / 2.336 assertions** (độ phủ dòng **89,7%**, vượt ngưỡng bắt buộc 60% trên CI).
  - Frontend Guest JS/Playwright: **38/38 PASS** (`8` tệp `*.test.cjs`, dùng API mock cho kiểm thử DOM/luồng giao diện).
  - Frontend Staff JS/Playwright: **28/28 PASS** (`8` tệp `*.test.cjs`, dùng API mock cho kiểm thử giao diện quản trị).
  - Playwright API E2E với Laravel thật (SQLite cô lập): **2/2 PASS**.
- Chi tiết lịch sử các mốc kiểm chứng và nghiệm thu xem tại [PROJECT_CONTEXT.md](PROJECT_CONTEXT.md).
- **Chưa có cổng thanh toán/webhook trực tuyến:** hướng dẫn chuyển khoản là demo, khoản cọc do Staff xác nhận thủ công (`deposit_received_at`). Không chuyển tiền thật theo thông tin demo.
- **Phạm vi ngoài luồng hiện tại:** khôi phục mật khẩu đã loại khỏi phạm vi vì chưa có API; cập nhật hồ sơ và đánh giá lưu trú chưa có API backend hoàn chỉnh; Guest liên hệ lễ tân để hủy booking (backend có policy cho `POST /api/bookings/{id}/cancel`).
- **Môi trường vận hành chính:** ứng dụng chạy local qua Laravel (`php artisan serve`) + HTTP Server/Live Server hoặc Docker Compose.

## Tài liệu thiết kế và demo

- **Video Demo (YouTube):** <https://youtu.be/dCHreLVBamQ?si=kb2Yy2ca1xmZIJgz>.
- **Hồ sơ nộp bài cuối kỳ:** [Báo cáo cuối kỳ (PDF)](docs/52400078_52400263_52400275_52400277_52400286_52400290.pdf), [SRS (PDF)](docs/SRS_NhomCopyPaste.pdf), [SDDD (PDF)](docs/SDDD_NhomCopyPaste.pdf), [PCL (PDF)](docs/PCL_NhomCopyPaste.pdf), [PCL (Excel)](docs/PCL_NhomCopyPaste.xlsx).
- **Hướng dẫn kỹ thuật & kịch bản:** [Hướng dẫn Guest Portal](docs/FRONTEND_GUIDE.md), [Hướng dẫn Staff Portal](HotelReservation/frontend/staff/README.md), [Kịch bản demo 10 bước](docs/DEMO_SCRIPT.md).
- **Đặc tả API & sơ đồ gốc:** [API Reference](API.md), [OpenAPI 3.1](docs/openapi-spec.yaml), [ERD nguồn (draw.io)](erd_done.drawio) / [ERD (PNG)](erd_done.drawio.png), [Schema SQL Server](hotel_database_sqlserver.sql).
- **Sơ đồ UML rời (lưu trữ tham khảo):** [Use case](docs/uml-usecase-diagram.pdf), [Activity — đặt phòng](docs/uml-activity-booking.pdf), [Sequence — đặt phòng](docs/uml-sequence-booking.pdf), [Class — Service/Billing](docs/uml-class-diagram.pdf), [Sequence — checkout](docs/uml-sequence-checkout.pdf). *(Bộ sơ đồ UML 2.5 mới nhất đã đồng bộ đầy đủ trong Báo cáo cuối kỳ và tài liệu SDDD.)*

## Docker Compose — tùy chọn từ main

Repo có [docker-compose.yml](docker-compose.yml), [Dockerfile](HotelReservation/backend/Dockerfile) và [entrypoint](HotelReservation/backend/docker-entrypoint.sh) do nhóm bổ sung. Compose chạy Laravel API cổng 8000 và MySQL 8 cổng 3306; frontend vẫn mở bằng HTTP server/Live Server riêng như hướng dẫn trên.

**Chỉ dùng môi trường demo riêng:** entrypoint chạy migration và `db:seed --force` mỗi lần container app khởi động, có thể cập nhật dữ liệu mẫu. Không trỏ tới DB đang nghiệm thu; không chạy song song với backend local nếu cổng 8000 đang dùng. Cấu hình key/mật khẩu trong Compose là mẫu cho local, cần thay trước khi triển khai ngoài máy.

Từ gốc repository có Docker Compose:

```powershell
docker compose up -d --build
docker compose logs -f app
```

Khi API sẵn sàng, có thể chạy test backend trong container:

```powershell
docker compose exec app php artisan test
```

Dừng bằng `docker compose down`; dữ liệu MySQL được lưu trong volume. Không thêm `-v` nếu cần giữ dữ liệu. Ảnh upload chưa được Compose cấu hình volume riêng, nên không coi container là bản sao lưu ảnh. Luồng Docker với HotelUpdate chưa được kiểm chứng trong lần tích hợp này; cách chạy local ở đầu README vẫn là hướng dẫn chính.
