<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Api\StaffBookingController;
use App\Http\Controllers\Api\StaffHousekeepingController;
use App\Http\Controllers\Api\RoomStatusController;
use App\Http\Controllers\Api\RoomTypeController;
use App\Http\Controllers\Api\StaffRoomController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\ServiceOrderController;
use App\Http\Controllers\Api\SiteSettingController;
use Illuminate\Support\Facades\Route;

Route::get('/staff/reports/completed-stay-receipts', [\App\Http\Controllers\Api\ReportController::class, 'completedStayReceipts'])
    ->middleware(['auth:sanctum', 'active', 'role:receptionist,billing,admin,manager']);

Route::prefix('staff/rooms')->middleware(['auth:sanctum', 'active', 'role:admin,manager'])->group(function (): void {
    Route::get('/', [StaffRoomController::class, 'index']);
    Route::post('/', [StaffRoomController::class, 'store']);
    Route::patch('/{id}', [StaffRoomController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [StaffRoomController::class, 'destroy'])->whereNumber('id');
});

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])
         ->middleware('throttle:10,15');
    Route::post('/login', [AuthController::class, 'login'])
         ->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// Module Quản lý Dịch vụ (Services)
Route::prefix('services')->group(function (): void {
    Route::get('/', [ServiceController::class, 'index']);
    Route::get('/{id}', [ServiceController::class, 'show']);
    Route::post('/', [ServiceController::class, 'store'])
         ->middleware(['auth:sanctum', 'active', 'role:admin,manager']);
    Route::patch('/{id}', [ServiceController::class, 'update'])->whereNumber('id')
        ->middleware(['auth:sanctum', 'active', 'role:admin,manager']);
    Route::delete('/{id}', [ServiceController::class, 'destroy'])->whereNumber('id')
        ->middleware(['auth:sanctum', 'active', 'role:admin,manager']);
});
Route::get('/staff/services', [ServiceController::class, 'managedIndex'])
    ->middleware(['auth:sanctum', 'active', 'role:admin,manager']);

// Module Đơn dịch vụ (Service Orders)
Route::prefix('service-orders')->middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/', [ServiceOrderController::class, 'index'])
         ->middleware('role:service_staff,receptionist,admin,manager');
    Route::post('/', [ServiceOrderController::class, 'store'])
         ->middleware('role:guest,receptionist,admin,manager');
    Route::patch('/{id}/status', [ServiceOrderController::class, 'updateStatus'])
         ->middleware('role:service_staff,receptionist,admin,manager');
    Route::post('/{id}/post-delivery-adjustment', [ServiceOrderController::class, 'postDeliveryAdjustment'])
         ->middleware('role:admin,manager');
    Route::post('/{id}/pay', [ServiceOrderController::class, 'pay'])
         ->middleware('role:billing,receptionist,admin,manager');
});

// Module Bảng kê, Phụ thu trả phòng muộn & Hóa đơn theo Booking
Route::prefix('bookings/{booking_id}')->middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/service-orders', [ServiceOrderController::class, 'bookingHistory'])
         ->middleware('role:guest,receptionist,admin,manager');
    Route::get('/invoice/preview', [InvoiceController::class, 'preview'])
         ->middleware('role:guest,receptionist,billing,admin,manager');
    Route::post('/late-checkout', [InvoiceController::class, 'calculateLateCheckout'])
         ->middleware('role:billing,receptionist,admin,manager');
    Route::post('/invoice', [InvoiceController::class, 'generate'])
         ->middleware('role:billing,receptionist,admin,manager');
});

// Module Quản lý Hóa đơn & Thanh toán (Invoices & Billing)
Route::prefix('invoices')->middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/', [InvoiceController::class, 'index'])
         ->middleware('role:guest,billing,receptionist,admin,manager');
    Route::get('/{id}', [InvoiceController::class, 'show'])
         ->middleware('role:guest,billing,receptionist,admin,manager');
    Route::post('/{id}/pay', [InvoiceController::class, 'recordPayment'])
         ->middleware('role:billing,receptionist,admin,manager');
    Route::post('/{id}/close', [InvoiceController::class, 'closeInvoice'])
         ->middleware('role:billing,admin,manager');
});

// Module Phòng & Trạng thái phòng (Rooms & Housekeeping)
Route::prefix('rooms')->group(function (): void {
    Route::get('/', [ReservationController::class, 'index']);
    Route::get('/available', [ReservationController::class, 'getAvailableRooms']);
    Route::get('/{id}', [ReservationController::class, 'showRoom']);
    Route::patch('/{id}/status', [RoomStatusController::class, 'update'])
         ->middleware(['auth:sanctum', 'active', 'role:housekeeping,admin,manager']);
});

// Module Đặt phòng (Bookings, Check-in, Check-out & Hủy hoàn cọc BR-06)
Route::prefix('bookings')->middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/', [ReservationController::class, 'indexBookings'])
         ->middleware('role:guest,receptionist,admin,billing,manager');
    Route::post('/', [ReservationController::class, 'createBooking'])
         ->middleware('role:guest,receptionist,admin,billing,manager');
    Route::get('/{id}', [ReservationController::class, 'showBooking'])
         ->middleware('role:guest,receptionist,admin,billing,manager');
    Route::patch('/{id}', [ReservationController::class, 'updateBooking'])
         ->middleware('role:guest,receptionist,admin,billing,manager');
    Route::post('/{id}/cancel', [ReservationController::class, 'cancelBooking'])
         ->middleware('role:guest,receptionist,admin,billing,manager');
    Route::post('/{id}/check-in', [ReservationController::class, 'checkIn'])
         ->middleware('role:receptionist,admin,manager');
    Route::post('/{id}/check-out', [ReservationController::class, 'checkOut'])
         ->middleware('role:receptionist,admin,manager');
});

Route::prefix('staff/bookings')->middleware(['auth:sanctum', 'active', 'role:receptionist,admin,manager'])->group(function (): void {
    Route::get('/', [StaffBookingController::class, 'index']);
    Route::get('/{id}', [StaffBookingController::class, 'show'])->whereNumber('id');
    Route::post('/', [StaffBookingController::class, 'store']);
    Route::post('/{id}/deposit', [StaffBookingController::class, 'confirmDeposit'])->whereNumber('id');
    Route::post('/{id}/check-in', [StaffBookingController::class, 'checkIn'])->whereNumber('id');
    Route::get('/{id}/checkout', [StaffBookingController::class, 'preview'])->whereNumber('id');
});

Route::post('/staff/bookings/{id}/checkout', [StaffBookingController::class, 'checkout'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'active', 'role:receptionist,billing,admin,manager']);

Route::post('/staff/service-orders', [ServiceOrderController::class, 'store'])
    ->middleware(['auth:sanctum', 'active', 'role:receptionist,admin,manager']);

Route::prefix('staff/housekeeping/tasks')->middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/', [StaffHousekeepingController::class, 'index'])->middleware('role:housekeeping,receptionist,admin,manager');
    Route::patch('/{id}', [StaffHousekeepingController::class, 'update'])->whereNumber('id')
        ->middleware('role:housekeeping,admin,manager');
});

// Module Hạng phòng & Ảnh hạng phòng (Room Types)
Route::prefix('room-types')->group(function (): void {
    Route::get('/', [RoomTypeController::class, 'index']);
    Route::get('/{id}', [RoomTypeController::class, 'show'])->whereNumber('id');
    Route::get('/{id}/images/{imageId}/file', [RoomTypeController::class, 'serveImageFile'])
         ->whereNumber(['id', 'imageId']);

    Route::middleware(['auth:sanctum', 'active', 'role:admin'])->group(function (): void {
        Route::post('/', [RoomTypeController::class, 'store']);
        Route::patch('/{id}', [RoomTypeController::class, 'update'])->whereNumber('id');
        Route::post('/{id}/images', [RoomTypeController::class, 'uploadImages'])->whereNumber('id');
        Route::patch('/{id}/images/{imageId}/primary', [RoomTypeController::class, 'setPrimaryImage'])
             ->whereNumber(['id', 'imageId']);
        Route::delete('/{id}/images/{imageId}', [RoomTypeController::class, 'deleteImage'])
             ->whereNumber(['id', 'imageId']);
    });
});

// Cấu hình giao diện công khai & quản trị viên
Route::prefix('settings')->group(function (): void {
    Route::get('/hero-image', [SiteSettingController::class, 'showHeroImage']);
    Route::get('/hero-image/file', [SiteSettingController::class, 'serveHeroImageFile']);
    Route::post('/hero-image', [SiteSettingController::class, 'updateHeroImage'])
         ->middleware(['auth:sanctum', 'active', 'role:admin']);
    Route::delete('/hero-image', [SiteSettingController::class, 'resetHeroImage'])
         ->middleware(['auth:sanctum', 'active', 'role:admin']);
});
