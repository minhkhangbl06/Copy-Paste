-- =========================================================================================
-- THIẾT KẾ SCHEMA CSDL TRÊN MICROSOFT SQL SERVER (SSMS / T-SQL)
-- Đồng bộ với Laravel Migrations tại: HotelReservation/backend/database/migrations/
-- và dữ liệu mẫu tại: HotelReservation/backend/database/seeders/DatabaseSeeder.php
-- Lưu ý: Ứng dụng local/CI chạy chính thức qua Laravel Migrations (SQLite / MySQL).
-- =========================================================================================
USE master;
GO

IF EXISTS (SELECT name FROM sys.databases WHERE name = N'hotel_management_db')
BEGIN
    ALTER DATABASE hotel_management_db SET SINGLE_USER WITH ROLLBACK IMMEDIATE;
    DROP DATABASE hotel_management_db;
END
GO

CREATE DATABASE hotel_management_db COLLATE Latin1_General_100_CI_AS_SC_UTF8;
GO

USE hotel_management_db;
GO

-- =========================================================================================
-- 1. AUTHENTICATION, ROLES & AUDIT
-- =========================================================================================

CREATE TABLE roles (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    role_code NVARCHAR(30) NOT NULL UNIQUE,
    role_name NVARCHAR(100) NOT NULL,
    description NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE users (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    name NVARCHAR(255) NOT NULL,
    email NVARCHAR(255) NOT NULL UNIQUE,
    email_verified_at DATETIME2 NULL,
    role NVARCHAR(30) NOT NULL DEFAULT N'guest',
    phone NVARCHAR(30) NULL,
    national_id NVARCHAR(50) NULL,
    status NVARCHAR(20) NOT NULL DEFAULT N'ACTIVE' CHECK (status IN (N'ACTIVE', N'INACTIVE', N'LOCKED')),
    last_login_at DATETIME2 NULL,
    password NVARCHAR(255) NOT NULL,
    remember_token NVARCHAR(100) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE personal_access_tokens (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    tokenable_type NVARCHAR(255) NOT NULL,
    tokenable_id BIGINT NOT NULL,
    name NVARCHAR(MAX) NOT NULL,
    token NVARCHAR(64) NOT NULL UNIQUE,
    abilities NVARCHAR(MAX) NULL,
    last_used_at DATETIME2 NULL,
    expires_at DATETIME2 NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE audit_logs (
    log_id BIGINT IDENTITY(1,1) PRIMARY KEY,
    actor_id BIGINT NULL,
    action NVARCHAR(100) NOT NULL,
    entity_type NVARCHAR(100) NOT NULL,
    entity_id BIGINT NULL,
    old_value NVARCHAR(MAX) NULL,
    new_value NVARCHAR(MAX) NULL,
    ip_address NVARCHAR(45) NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_audit_logs_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
);
GO

-- =========================================================================================
-- 2. ROOM TYPES, IMAGES, ROOMS & RATES
-- =========================================================================================

CREATE TABLE room_types (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    name NVARCHAR(100) NOT NULL UNIQUE,
    base_price DECIMAL(12,2) NOT NULL DEFAULT 500000.00 CHECK (base_price >= 0),
    max_guests TINYINT NOT NULL DEFAULT 2 CHECK (max_guests BETWEEN 1 AND 20),
    bed_count TINYINT NOT NULL DEFAULT 1 CHECK (bed_count >= 1),
    bed_type NVARCHAR(50) NOT NULL DEFAULT N'King',
    area_sqm DECIMAL(6,2) NULL,
    amenities NVARCHAR(MAX) NULL, -- JSON array
    description NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE room_type_images (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    room_type_id BIGINT NOT NULL,
    path NVARCHAR(255) NOT NULL,
    alt_text NVARCHAR(255) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_primary BIT NOT NULL DEFAULT 0,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_room_type_images_room_type FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE
);
GO

CREATE TABLE rooms (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    room_number NVARCHAR(255) NOT NULL UNIQUE,
    room_type_id BIGINT NULL,
    room_type NVARCHAR(255) NOT NULL DEFAULT N'Standard', -- trường tương thích
    price_per_night DECIMAL(12,2) NOT NULL CHECK (price_per_night >= 0),
    status NVARCHAR(255) NOT NULL DEFAULT N'available'
        CHECK (status IN (N'available', N'occupied', N'dirty', N'cleaning', N'maintenance', N'clean')),
    floor INT NOT NULL DEFAULT 1,
    is_active BIT NOT NULL DEFAULT 1,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_rooms_room_types FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE SET NULL
);
GO

CREATE TABLE room_rates (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    room_type_id BIGINT NOT NULL,
    stay_date DATE NOT NULL,
    rate DECIMAL(12,2) NOT NULL CHECK (rate >= 0),
    rule_type NVARCHAR(30) NOT NULL DEFAULT N'BASE' CHECK (rule_type IN (N'BASE', N'WEEKEND', N'HOLIDAY', N'PROMOTION')),
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT uq_room_type_stay_date UNIQUE (room_type_id, stay_date),
    CONSTRAINT FK_room_rates_room_types FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE
);
GO

-- =========================================================================================
-- 3. BOOKINGS, ALLOCATIONS & ROOM NIGHTS
-- =========================================================================================

CREATE TABLE bookings (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    booking_code NVARCHAR(255) NOT NULL UNIQUE,
    room_id BIGINT NULL, -- cột legacy tương thích
    user_id BIGINT NULL,
    guest_name NVARCHAR(255) NOT NULL,
    guest_phone NVARCHAR(255) NULL,
    guest_email NVARCHAR(255) NULL,
    guests INT NULL,
    check_in_date DATE NOT NULL,
    check_out_date DATE NOT NULL,
    actual_checkout_at DATETIME2 NULL,
    total_room_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 CHECK (total_room_amount >= 0),
    deposit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 CHECK (deposit_amount >= 0),
    deposit_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 CHECK (deposit_paid_amount >= 0),
    deposit_received_at DATETIME2 NULL,
    status NVARCHAR(20) NOT NULL DEFAULT N'confirmed'
        CHECK (status IN (N'pending', N'confirmed', N'checked_in', N'checked_out', N'cancelled')),
    notes NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT CHK_booking_dates CHECK (check_out_date > check_in_date),
    CONSTRAINT FK_bookings_room_legacy FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE SET NULL,
    CONSTRAINT FK_bookings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
GO

CREATE TABLE booking_rooms (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    booking_id BIGINT NOT NULL,
    room_id BIGINT NOT NULL,
    check_in_date DATE NOT NULL,
    check_out_date DATE NOT NULL,
    price_per_night DECIMAL(12,2) NOT NULL CHECK (price_per_night >= 0),
    total_room_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 CHECK (total_room_amount >= 0),
    status NVARCHAR(30) NOT NULL DEFAULT N'reserved'
        CHECK (status IN (N'reserved', N'occupied', N'checked_out', N'cancelled')),
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT uq_booking_room UNIQUE (booking_id, room_id),
    CONSTRAINT CHK_booking_room_dates CHECK (check_out_date > check_in_date),
    CONSTRAINT FK_booking_rooms_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT FK_booking_rooms_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE NO ACTION
);
GO

CREATE TABLE room_nights (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    booking_room_id BIGINT NOT NULL,
    room_id BIGINT NOT NULL,
    stay_date DATE NOT NULL,
    rate_applied DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    rate DECIMAL(12,2) NULL,
    price DECIMAL(12,2) NULL,
    status NVARCHAR(30) NOT NULL DEFAULT N'reserved'
        CHECK (status IN (N'reserved', N'occupied', N'released')),
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT uq_room_night_slot UNIQUE (room_id, stay_date),
    CONSTRAINT uq_booking_room_night UNIQUE (booking_room_id, stay_date),
    CONSTRAINT FK_room_nights_booking_room FOREIGN KEY (booking_room_id) REFERENCES booking_rooms(id) ON DELETE CASCADE,
    CONSTRAINT FK_room_nights_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE NO ACTION
);
GO

-- =========================================================================================
-- 4. SERVICES & SERVICE ORDERS
-- =========================================================================================

CREATE TABLE services (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    name NVARCHAR(255) NOT NULL,
    category NVARCHAR(255) NULL,
    price DECIMAL(12,2) NOT NULL CHECK (price >= 0),
    unit NVARCHAR(255) NOT NULL DEFAULT N'lần',
    description NVARCHAR(MAX) NULL,
    is_available BIT NOT NULL DEFAULT 1,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

CREATE TABLE service_orders (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    order_code NVARCHAR(255) NOT NULL UNIQUE,
    booking_id BIGINT NOT NULL,
    booking_room_id BIGINT NULL,
    room_id BIGINT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 CHECK (total_amount >= 0),
    status NVARCHAR(20) NOT NULL DEFAULT N'pending'
        CHECK (status IN (N'pending', N'confirmed', N'in_progress', N'delivered', N'cancelled')),
    charge_to_room BIT NOT NULL DEFAULT 1,
    is_paid BIT NOT NULL DEFAULT 0,
    notes NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_service_orders_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT FK_service_orders_booking_room FOREIGN KEY (booking_room_id) REFERENCES booking_rooms(id) ON DELETE NO ACTION,
    CONSTRAINT FK_service_orders_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE NO ACTION
);
GO

CREATE TABLE service_order_items (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    service_order_id BIGINT NOT NULL,
    service_id BIGINT NOT NULL,
    quantity INT NOT NULL DEFAULT 1 CHECK (quantity > 0),
    price_at_order DECIMAL(12,2) NOT NULL CHECK (price_at_order >= 0),
    subtotal DECIMAL(12,2) NOT NULL CHECK (subtotal >= 0),
    unit_price DECIMAL(12,2) NULL,
    amount DECIMAL(12,2) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_order_items_order FOREIGN KEY (service_order_id) REFERENCES service_orders(id) ON DELETE CASCADE,
    CONSTRAINT FK_order_items_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE NO ACTION
);
GO

-- =========================================================================================
-- 5. INVOICES & PAYMENTS
-- =========================================================================================

CREATE TABLE invoices (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    invoice_code NVARCHAR(255) NOT NULL UNIQUE,
    booking_id BIGINT NOT NULL,
    room_charges DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    service_charges DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    late_checkout_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    other_surcharges DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    deposit_deducted DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    status NVARCHAR(20) NOT NULL DEFAULT N'unpaid'
        CHECK (status IN (N'unpaid', N'partially_paid', N'paid', N'cancelled')),
    issued_at DATETIME2 NULL,
    quoted_checkout_at DATETIME2 NULL,
    paid_at DATETIME2 NULL,
    closed_at DATETIME2 NULL,
    notes NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT uq_invoice_booking UNIQUE (booking_id),
    CONSTRAINT FK_invoices_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
);
GO

CREATE TABLE invoice_items (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    invoice_id BIGINT NOT NULL,
    booking_room_id BIGINT NULL,
    room_id BIGINT NULL,
    item_type NVARCHAR(50) NOT NULL,
    description NVARCHAR(255) NOT NULL,
    reference_id BIGINT NULL,
    reference_type NVARCHAR(60) NULL,
    quantity INT NOT NULL DEFAULT 1,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_invoice_items_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    CONSTRAINT FK_invoice_items_booking_room FOREIGN KEY (booking_room_id) REFERENCES booking_rooms(id) ON DELETE NO ACTION,
    CONSTRAINT FK_invoice_items_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE NO ACTION
);
GO

CREATE TABLE payments (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    invoice_id BIGINT NULL,
    service_order_id BIGINT NULL,
    amount DECIMAL(12,2) NOT NULL CHECK (amount > 0),
    payment_method NVARCHAR(20) NOT NULL DEFAULT N'cash'
        CHECK (payment_method IN (N'cash', N'credit_card', N'bank_transfer', N'vnpay', N'momo')),
    transaction_code NVARCHAR(255) NULL,
    status NVARCHAR(20) NOT NULL DEFAULT N'success'
        CHECK (status IN (N'pending', N'success', N'failed')),
    notes NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_payments_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE NO ACTION,
    CONSTRAINT FK_payments_service_order FOREIGN KEY (service_order_id) REFERENCES service_orders(id) ON DELETE NO ACTION
);
GO

CREATE UNIQUE NONCLUSTERED INDEX uq_payments_transaction_code
    ON payments (transaction_code)
    WHERE transaction_code IS NOT NULL;
GO

-- =========================================================================================
-- 6. HOUSEKEEPING, REVIEWS, NOTIFICATIONS & SITE SETTINGS
-- =========================================================================================

CREATE TABLE housekeeping_tasks (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    room_id BIGINT NOT NULL,
    booking_id BIGINT NULL,
    assigned_to BIGINT NULL,
    task_type NVARCHAR(40) NOT NULL DEFAULT N'checkout_clean',
    status NVARCHAR(30) NOT NULL DEFAULT N'pending',
    notes NVARCHAR(MAX) NULL,
    scheduled_at DATETIME2 NULL,
    completed_at DATETIME2 NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_housekeeping_tasks_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE NO ACTION,
    CONSTRAINT FK_housekeeping_tasks_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
    CONSTRAINT FK_housekeeping_tasks_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL
);
GO

CREATE TABLE housekeeping_events (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    task_id BIGINT NOT NULL,
    actor_id BIGINT NULL,
    event_type NVARCHAR(60) NOT NULL,
    from_status NVARCHAR(30) NULL,
    to_status NVARCHAR(30) NULL,
    note NVARCHAR(MAX) NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_housekeeping_events_task FOREIGN KEY (task_id) REFERENCES housekeeping_tasks(id) ON DELETE CASCADE,
    CONSTRAINT FK_housekeeping_events_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
);
GO

CREATE TABLE reviews (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    booking_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    rating TINYINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment NVARCHAR(MAX) NULL,
    is_visible BIT NOT NULL DEFAULT 1,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT uq_review_booking UNIQUE (booking_id),
    CONSTRAINT FK_reviews_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT FK_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
GO

CREATE TABLE notifications (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    user_id BIGINT NOT NULL,
    type NVARCHAR(60) NOT NULL,
    title NVARCHAR(255) NOT NULL,
    body NVARCHAR(MAX) NULL,
    data NVARCHAR(MAX) NULL, -- JSON
    read_at DATETIME2 NULL,
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    CONSTRAINT FK_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
GO

CREATE TABLE site_settings (
    id BIGINT IDENTITY(1,1) PRIMARY KEY,
    [key] NVARCHAR(255) NOT NULL UNIQUE,
    [value] NVARCHAR(MAX) NULL,
    meta NVARCHAR(MAX) NULL, -- JSON
    created_at DATETIME2 NULL DEFAULT SYSUTCDATETIME(),
    updated_at DATETIME2 NULL DEFAULT SYSUTCDATETIME()
);
GO

-- =========================================================================================
-- 7. INDEXES TƯƠNG ỨNG MIGRATIONS
-- =========================================================================================

CREATE NONCLUSTERED INDEX IX_personal_access_tokens_tokenable ON personal_access_tokens (tokenable_type, tokenable_id);
CREATE NONCLUSTERED INDEX IX_personal_access_tokens_expires ON personal_access_tokens (expires_at);
CREATE NONCLUSTERED INDEX IX_booking_rooms_lookup ON booking_rooms (room_id, check_in_date, check_out_date);
CREATE NONCLUSTERED INDEX IX_booking_rooms_status ON booking_rooms (booking_id, status);
CREATE NONCLUSTERED INDEX IX_room_nights_status ON room_nights (room_id, stay_date, status);
CREATE NONCLUSTERED INDEX IX_invoice_items_type ON invoice_items (invoice_id, item_type);
CREATE NONCLUSTERED INDEX IX_housekeeping_tasks_room_status ON housekeeping_tasks (room_id, status);
CREATE NONCLUSTERED INDEX IX_housekeeping_tasks_assignee ON housekeeping_tasks (assigned_to, status);
CREATE NONCLUSTERED INDEX IX_housekeeping_tasks_booking ON housekeeping_tasks (booking_id);
CREATE NONCLUSTERED INDEX IX_housekeeping_events_task ON housekeeping_events (task_id);
CREATE NONCLUSTERED INDEX IX_reviews_user_rating ON reviews (user_id, rating);
CREATE NONCLUSTERED INDEX IX_notifications_user_read ON notifications (user_id, read_at);
GO

-- =========================================================================================
-- 8. DỮ LIỆU MẪU ĐỒNG BỘ VỚI DatabaseSeeder.php
-- =========================================================================================

SET IDENTITY_INSERT roles ON;
INSERT INTO roles (id, role_code, role_name, description) VALUES
(1, N'admin', N'Quản trị viên / Quản lý', N'Toàn quyền điều hành và cấu hình hệ thống'),
(2, N'receptionist', N'Lễ tân', N'Quản lý đặt phòng, check-in, check-out và tiếp nhận yêu cầu của khách'),
(3, N'billing', N'Thu ngân', N'Xử lý hóa đơn, thanh toán và báo cáo doanh thu'),
(4, N'housekeeping', N'Nhân viên buồng phòng', N'Cập nhật tình trạng dọn phòng và kiểm tra phòng'),
(5, N'service_staff', N'Nhân viên dịch vụ', N'Tiếp nhận và phục vụ các đơn gọi đồ ăn, minibar, spa'),
(6, N'guest', N'Khách hàng', N'Tra cứu phòng, đặt phòng, gọi dịch vụ và xem hóa đơn của chính mình');
SET IDENTITY_INSERT roles OFF;
GO

-- Mật khẩu mẫu cho các tài khoản .example.test là Password@123 (thay hash thực tế khi tạo bằng Laravel)
SET IDENTITY_INSERT users ON;
INSERT INTO users (id, name, email, role, phone, status, password) VALUES
(1, N'Võ Giám Đốc (Admin/Manager)', N'admin@hotel.example.test', N'admin', N'0956789012', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(2, N'Admin Root', N'admin@hotel.com', N'admin', N'0956789000', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(3, N'Trần Thị Lễ Tân (Receptionist)', N'receptionist@hotel.example.test', N'receptionist', N'0912345678', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(4, N'Hoàng Thu Ngân (Billing)', N'billing@hotel.example.test', N'billing', N'0945678901', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(5, N'Lê Văn Buồng Phòng (Housekeeping)', N'housekeeping@hotel.example.test', N'housekeeping', N'0923456789', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(6, N'Phạm Bếp Trưởng (Room Service)', N'service@hotel.example.test', N'service_staff', N'0934567890', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(7, N'Nguyễn Văn An (Guest 1)', N'guest@hotel.example.test', N'guest', N'0901234567', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly'),
(8, N'Lê Thị Bình (Guest 2)', N'guest2@hotel.example.test', N'guest', N'0909998888', N'ACTIVE', N'$2y$12$demoPasswordHashForSeedOnly');
SET IDENTITY_INSERT users OFF;
GO

SET IDENTITY_INSERT room_types ON;
INSERT INTO room_types (id, name, base_price, max_guests, bed_count, bed_type, area_sqm, amenities, description) VALUES
(1, N'Standard Single', 450000.00, 1, 1, N'Single', 20.00, N'["wifi","ac","tv","desk","hot_water"]', N'Phòng tiêu chuẩn 1 giường đơn ấm cúng, phù hợp cho khách đi công tác một mình.'),
(2, N'Standard Double', 600000.00, 2, 1, N'Queen', 25.00, N'["wifi","ac","tv","refrigerator","hot_water"]', N'Phòng tiêu chuẩn 1 giường đôi cho cặp đôi hoặc 2 người bạn.'),
(3, N'Deluxe Double', 850000.00, 2, 1, N'King', 35.00, N'["wifi","ac","smart_tv","bathtub","minibar","balcony"]', N'Phòng Deluxe sang trọng với ban công view vườn thoáng đãng và bồn tắm nằm thư giãn.'),
(4, N'Suite Ocean View', 1500000.00, 3, 2, N'King + SofaBed', 55.00, N'["wifi","ac","smart_tv","jacuzzi","minibar","sea_view_balcony","espresso_machine"]', N'Phòng Suite cao cấp nhìn thẳng ra biển, bồn sục Jacuzzi riêng và ban công ngắm hoàng hôn.'),
(5, N'Family Suite', 1800000.00, 4, 2, N'2 Queens', 65.00, N'["wifi","ac","smart_tv","bathtub","kitchenette","dining_table"]', N'Không gian rộng rãi với 2 phòng ngủ kết nối, có bàn ăn và khu bếp nhẹ cho cả gia đình.');
SET IDENTITY_INSERT room_types OFF;
GO

SET IDENTITY_INSERT rooms ON;
INSERT INTO rooms (id, room_number, room_type_id, room_type, price_per_night, floor, status, is_active) VALUES
(1, N'101', 3, N'Deluxe Double', 800000.00, 1, N'occupied', 1),
(2, N'102', 1, N'Standard Single', 500000.00, 1, N'available', 1),
(3, N'103', 2, N'Standard Double', 600000.00, 1, N'dirty', 1),
(4, N'201', 3, N'Deluxe Double', 850000.00, 2, N'occupied', 1),
(5, N'202', 3, N'Deluxe Double', 850000.00, 2, N'available', 1),
(6, N'203', 3, N'Deluxe Double', 850000.00, 2, N'maintenance', 1),
(7, N'301', 4, N'Suite Ocean View', 1500000.00, 3, N'occupied', 1),
(8, N'302', 4, N'Suite Ocean View', 1500000.00, 3, N'available', 1),
(9, N'401', 5, N'Family Suite', 1800000.00, 4, N'available', 1),
(10, N'402', 5, N'Family Suite', 1800000.00, 4, N'available', 1);
SET IDENTITY_INSERT rooms OFF;
GO

SET IDENTITY_INSERT services ON;
INSERT INTO services (id, name, category, price, unit, description, is_available) VALUES
(1, N'Phở Bò Đặc Biệt', N'food', 75000.00, N'tô', N'Phở bò tái nạm gầu nóng hổi phục vụ tận phòng', 1),
(2, N'Cơm Gà Hải Nam', N'food', 85000.00, N'phần', N'Cơm gà kèm canh rong biển', 1),
(3, N'Bò Bít Tết Úc Sốt Tiêu', N'food', 220000.00, N'phần', N'Bò bít tết hảo hạng kèm khoai tây chiên', 1),
(4, N'Coca Cola (Lon)', N'minibar', 25000.00, N'lon', N'Nước giải khát ướp lạnh', 1),
(5, N'Nước Suối Lavie 500ml', N'minibar', 15000.00, N'chai', N'Nước suối khoáng đóng chai', 1),
(6, N'Bia Heineken (Lon)', N'minibar', 35000.00, N'lon', N'Bia nhập khẩu ướp lạnh', 1),
(7, N'Giặt Sấy Lấy Liền', N'laundry', 60000.00, N'kg', N'Giặt sấy ủi giao trong vòng 4 tiếng', 1),
(8, N'Massage Body Tinh Dầu 60p', N'spa', 350000.00, N'vé', N'Dịch vụ spa thư giãn tại phòng', 1),
(9, N'Đưa Đón Sân Bay', N'transport', 250000.00, N'chuyến', N'Xe 7 chỗ đón tiễn sân bay theo giờ hẹn', 1);
SET IDENTITY_INSERT services OFF;
GO
