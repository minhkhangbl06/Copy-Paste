<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditFindingsRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role): User
    {
        return User::create([
            'name'     => ucfirst($role),
            'email'    => $role . '-' . uniqid() . '@example.test',
            'password' => Hash::make('Password@123'),
            'role'     => $role,
            'status'   => 'active',
        ]);
    }

    private function createRoom(string $number = '101', float $price = 500000): Room
    {
        $type = RoomType::firstOrCreate(
            ['name' => 'Deluxe Audit'],
            ['base_price' => $price, 'max_guests' => 2]
        );

        return Room::create([
            'room_number'     => $number,
            'room_type_id'    => $type->id,
            'room_type'       => $type->name,
            'price_per_night' => $price,
            'floor'           => 1,
            'status'          => 'available',
        ]);
    }

    public function test_unclosed_invoice_recalculates_after_partial_payment_and_blocks_payment_on_service_drift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('401', 500000);
            $service = Service::create([
                'name'         => 'Giặt ủi',
                'category'     => 'laundry',
                'price'        => 100000,
                'unit'         => 'lượt',
                'is_available' => true,
            ]);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Audit 1',
                'guest_phone'    => '0901112222',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');
            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');

            // Thu trước 100.000đ
            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 100000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-AUDIT-1',
            ])->assertOk()->assertJsonPath('data.invoice.status', 'partially_paid');

            // Phát sinh thêm dịch vụ 100.000đ -> thu tiền trên hóa đơn cũ bị chặn 409
            Sanctum::actingAs($receptionist);
            $extraOrderId = $this->postJson('/api/staff/service-orders', [
                'booking_id' => $bookingId,
                'room_id'    => $room->id,
                'items'      => [['service_id' => $service->id, 'quantity' => 1]],
            ])->assertCreated()->json('data.id');
            ServiceOrder::whereKey($extraOrderId)->update(['status' => 'delivered']);

            Sanctum::actingAs($billing);
            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 440000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-AUDIT-STALE',
            ])->assertConflict();

            // Cập nhật lại hóa đơn khi chưa đóng -> 200, giữ nguyên khoản thu 100.000đ
            $updated = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');

            $this->assertSame('partially_paid', $updated['status']);
            $this->assertEquals(648000.0, (float) $updated['total_amount']);

            // Thu đủ số dư còn lại (548.000đ) và đóng hóa đơn thành công
            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 548000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-AUDIT-2',
            ])->assertOk()->assertJsonPath('data.invoice.status', 'paid');

            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cannot_recalculate_invoice_total_below_already_paid_amount(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('405', 500000);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Overpaid',
                'guest_phone'    => '0905556666',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');
            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time'    => '2026-11-11 11:00:00',
                'other_surcharges' => 100000,
            ])->assertOk()->json('data');
            $this->assertEquals(648000.0, (float) $invoice['total_amount']);

            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 600000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-OVER-600K',
            ])->assertOk()->assertJsonPath('data.invoice.status', 'partially_paid');

            // Bỏ phụ thu làm tổng còn 540.000đ (< 600.000đ đã thu) -> phải chặn 409 và giữ nguyên hóa đơn
            $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time'    => '2026-11-11 11:00:00',
                'other_surcharges' => 0,
            ])->assertConflict();

            $this->assertDatabaseHas('invoices', [
                'id'           => $invoice['id'],
                'total_amount' => 648000,
                'status'       => 'partially_paid',
                'closed_at'    => null,
            ]);

            // Không thể đóng hóa đơn khi chưa xử lý đủ theo tổng gốc 648.000đ
            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertStatus(422);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_staff_checkout_blocks_closing_when_recalculated_total_is_below_paid_amount(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('406', 500000);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Receptionist Overpaid',
                'guest_phone'    => '0906667777',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');
            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            // Tạo hóa đơn dự kiến trả muộn 16:00 (500k + 250k + 8% VAT = 810.000đ), thu trước 800.000đ
            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 16:00:00',
            ])->assertOk()->json('data');
            $this->assertEquals(810000.0, (float) $invoice['total_amount']);

            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 800000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-RECEP-800K',
            ])->assertOk()->assertJsonPath('data.invoice.status', 'partially_paid');

            // Lễ tân checkout sớm lúc 11:00 -> tổng còn 540.000đ (< 800.000đ đã thu) -> phải chặn 409
            Sanctum::actingAs($receptionist);
            $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
                'amount'         => 0,
                'payment_method' => 'cash',
                'checkout_time'  => '2026-11-11 11:00:00',
            ])->assertConflict();

            $this->assertDatabaseHas('invoices', [
                'id'           => $invoice['id'],
                'total_amount' => 810000,
                'status'       => 'partially_paid',
                'closed_at'    => null,
            ]);
            $this->assertDatabaseHas('bookings', [
                'id'     => $bookingId,
                'status' => 'checked_in',
            ]);
            $this->assertDatabaseHas('rooms', [
                'id'     => $room->id,
                'status' => 'occupied',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_changing_room_after_draft_invoice_syncs_invoice_and_blocks_stale_payment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room500 = $this->createRoom('501', 500000);
            $room900 = $this->createRoom('502', 900000);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Doi Phong',
                'guest_phone'    => '0907778888',
                'room_ids'       => [$room500->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            Sanctum::actingAs($billing);
            $draft = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');
            $this->assertEquals(540000.0, (float) $draft['total_amount']);

            // Đổi từ phòng 500k sang phòng 900k -> hóa đơn nháp phải tự đồng bộ lên 972.000đ
            Sanctum::actingAs($receptionist);
            $this->patchJson("/api/bookings/{$bookingId}", [
                'room_ids' => [$room900->id],
            ])->assertOk();

            $this->assertDatabaseHas('invoices', [
                'id'           => $draft['id'],
                'room_charges' => 900000,
                'total_amount' => 972000,
            ]);

            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            Sanctum::actingAs($billing);
            $this->postJson("/api/invoices/{$draft['id']}/pay", [
                'amount'           => 972000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-SWAP-972K',
            ])->assertOk()->assertJsonPath('data.invoice.status', 'paid');
            $this->postJson("/api/invoices/{$draft['id']}/close")->assertOk();

            // Nếu hóa đơn bị lệch tiền phòng so với booking -> chặn thu và chặn đóng (409)
            Sanctum::actingAs($receptionist);
            $booking2Id = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Lech Hoa Don',
                'guest_phone'    => '0907779999',
                'room_ids'       => [$room500->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');
            Sanctum::actingAs($receptionist);
            $this->postJson("/api/staff/bookings/{$booking2Id}/check-in")->assertOk();
            Sanctum::actingAs($billing);
            $staleInv = $this->postJson("/api/bookings/{$booking2Id}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');

            Booking::whereKey($booking2Id)->update(['total_room_amount' => 900000]);
            $this->postJson("/api/invoices/{$staleInv['id']}/pay", [
                'amount'           => 540000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-STALE-540K',
            ])->assertConflict();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_overdue_checked_in_room_is_excluded_from_today_availability_and_bookings(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-12 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $guest = $this->createUser('guest');
            $room = $this->createRoom('503', 500000);
            $room->update(['status' => 'occupied']);

            $overdue = Booking::create([
                'user_id'           => $guest->id,
                'room_id'           => $room->id,
                'booking_code'      => 'BK-OVERDUE-1',
                'guest_name'        => 'Khach Qua Han',
                'guest_phone'       => '0908881111',
                'check_in_date'     => '2026-11-10',
                'check_out_date'    => '2026-11-11',
                'total_room_amount' => 500000,
                'deposit_amount'    => 0,
                'status'            => 'checked_in',
            ]);
            $overdue->bookingRooms()->create([
                'room_id'           => $room->id,
                'check_in_date'     => '2026-11-10',
                'check_out_date'    => '2026-11-11',
                'price_per_night' => 500000,
                'total_room_amount' => 500000,
                'status'            => 'occupied',
            ]);

            $avail = $this->getJson('/api/rooms/available?check_in_date=2026-11-12&check_out_date=2026-11-13')
                ->assertOk()
                ->json('data.rooms');
            $this->assertFalse(collect($avail)->pluck('id')->contains($room->id));

            Sanctum::actingAs($receptionist);
            $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Moi Hom Nay',
                'guest_phone'    => '0908882222',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-13',
            ])->assertConflict();

            Sanctum::actingAs($guest);
            $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Moi Hom Nay',
                'guest_phone'    => '0908882222',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-13',
            ])->assertConflict();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_back_to_back_booking_same_checkout_day_is_allowed_before_noon_and_blocked_after_noon(): void
    {
        $receptionist = $this->createUser('receptionist');
        $guest = $this->createUser('guest');
        $room = $this->createRoom('504', 500000);
        $room->update(['status' => 'occupied']);

        $current = Booking::create([
            'user_id'           => $guest->id,
            'room_id'           => $room->id,
            'booking_code'      => 'BK-TURNAROUND-1',
            'guest_name'        => 'Khach Tra Hom Nay',
            'guest_phone'       => '0909991111',
            'check_in_date'     => '2026-11-10',
            'check_out_date'    => '2026-11-11',
            'total_room_amount' => 500000,
            'deposit_amount'    => 0,
            'status'            => 'checked_in',
        ]);
        $current->bookingRooms()->create([
            'room_id'           => $room->id,
            'check_in_date'     => '2026-11-10',
            'check_out_date'    => '2026-11-11',
            'price_per_night'   => 500000,
            'total_room_amount' => 500000,
            'status'            => 'occupied',
        ]);

        // 10:00 ngày 11 (trước giờ checkout 12:00) -> phòng vẫn đặt nối tiếp 11-12 bình thường
        Carbon::setTestNow(Carbon::parse('2026-11-11 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $avail = $this->getJson('/api/rooms/available?check_in_date=2026-11-11&check_out_date=2026-11-12')
                ->assertOk()
                ->json('data.rooms');
            $this->assertTrue(collect($avail)->pluck('id')->contains($room->id));

            Sanctum::actingAs($receptionist);
            $nextBookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Noi Tiep',
                'guest_phone'    => '0909992222',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-11',
                'check_out_date' => '2026-11-12',
            ])->assertCreated()->json('data.id');

            // Sau 12:00 (12:30 ngày 11) mà khách trước vẫn chưa checkout -> coi là quá hạn, chặn đặt thêm
            $this->postJson("/api/bookings/{$nextBookingId}/cancel")->assertOk();
            Carbon::setTestNow(Carbon::parse('2026-11-11 12:30:00', 'Asia/Ho_Chi_Minh'));
            $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Sau 12h',
                'guest_phone'    => '0909993333',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-11',
                'check_out_date' => '2026-11-12',
            ])->assertConflict();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_invoice_payment_requires_checked_in_and_cancel_blocks_paid_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('402', 500000);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Audit 2',
                'guest_phone'    => '0902223333',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');

            // Chưa check-in -> chặn ghi nhận thanh toán hóa đơn (409)
            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => 100000,
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-BEFORE-CHECKIN',
            ])->assertConflict();

            // Hủy booking khi hóa đơn chưa có thanh toán -> thành công và hóa đơn chuyển cancelled
            Sanctum::actingAs($receptionist);
            $this->postJson("/api/bookings/{$bookingId}/cancel")->assertOk();
            $this->assertDatabaseHas('invoices', ['id' => $invoice['id'], 'status' => 'cancelled']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_checkin_rejects_booking_outside_stay_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $room = $this->createRoom('403', 500000);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Audit 3',
                'guest_phone'    => '0903334444',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-15',
                'check_out_date' => '2026-11-16',
            ])->assertCreated()->json('data.id');

            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertConflict();
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'available']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_excessive_stay_nights_is_rejected_with_422_and_null_inputs_return_422(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $guest = $this->createUser('guest');
            $admin = $this->createUser('admin');
            $room = $this->createRoom('404', 500000);

            Sanctum::actingAs($guest);
            $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Year 9999',
                'guest_phone'    => '0904445555',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '9999-12-31',
            ])->assertUnprocessable();

            $bookingId = $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Null Check',
                'guest_phone'    => '0904445555',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            $this->patchJson("/api/bookings/{$bookingId}", [
                'room_ids' => null,
            ])->assertUnprocessable();

            Sanctum::actingAs($admin);
            $this->patchJson("/api/room-types/{$room->room_type_id}", [
                'bed_count' => null,
            ])->assertUnprocessable();

            // Cập nhật giá có sync_room_prices = true -> cập nhật giá phòng hiện tại nhưng giữ booking cũ
            $this->patchJson("/api/room-types/{$room->room_type_id}", [
                'base_price'       => 900000,
                'sync_room_prices' => true,
            ])->assertOk();

            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'price_per_night' => 900000]);
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'total_room_amount' => 500000]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_checkout_blocks_unpaid_separate_service_order_across_all_endpoints_and_preserves_state(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('406', 500000);
            $service = Service::create(['name' => 'Spa 200k', 'price' => 200000, 'is_available' => true]);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Tra Rieng',
                'guest_phone'    => '0906667777',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            $order = $this->postJson('/api/staff/service-orders', [
                'booking_id'     => $bookingId,
                'room_id'        => $room->id,
                'charge_to_room' => false,
                'items'          => [['service_id' => $service->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');
            ServiceOrder::whereKey($order['id'])->update(['status' => 'delivered']);

            $preview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")->assertOk()->json('data');
            $this->assertCount(1, $preview['blocking_service_orders']);
            $this->assertTrue($preview['blocking_service_orders'][0]['unpaid_separate']);

            // 1. Chặn qua /api/staff/bookings/{id}/checkout và giữ nguyên dữ liệu
            $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
                'amount'         => $preview['remaining'],
                'payment_method' => 'cash',
            ])->assertConflict();

            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
            $this->assertDatabaseCount('housekeeping_tasks', 0);

            // 2. Tạo & thu đủ hóa đơn phòng -> vẫn chặn qua /invoices/{id}/close và /bookings/{id}/check-out
            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');

            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => $invoice['total_amount'],
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-SEP-ROOM-1',
            ])->assertOk();

            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertConflict();

            Sanctum::actingAs($receptionist);
            $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
            $this->assertDatabaseCount('housekeeping_tasks', 0);
            $this->assertNull(\App\Models\Invoice::findOrFail($invoice['id'])->closed_at);

            // 3. Thanh toán đơn dịch vụ trả riêng rồi đóng hóa đơn thành công
            Sanctum::actingAs($billing);
            $this->postJson("/api/service-orders/{$order['id']}/pay", [
                'payment_method' => 'cash',
            ])->assertOk();

            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertOk();
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_out']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'dirty']);
            $this->assertDatabaseCount('housekeeping_tasks', 1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_checkout_blocks_unfinished_service_orders_across_all_endpoints_and_preserves_state(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('407', 500000);
            $service = Service::create(['name' => 'Giat ui', 'price' => 100000, 'is_available' => true]);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Cho Dich Vu',
                'guest_phone'    => '0907778888',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            $order = $this->postJson('/api/staff/service-orders', [
                'booking_id'     => $bookingId,
                'room_id'        => $room->id,
                'charge_to_room' => true,
                'items'          => [['service_id' => $service->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');

            $staffPreview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")->assertOk()->json('data');
            $this->assertCount(1, $staffPreview['blocking_service_orders']);
            $this->assertTrue($staffPreview['blocking_service_orders'][0]['unfinished']);

            Sanctum::actingAs($billing);
            $invoicePreview = $this->getJson("/api/bookings/{$bookingId}/invoice/preview")->assertOk()->json('data');
            $this->assertCount(1, $invoicePreview['blocking_service_orders']);

            // Chặn khi đơn đang pending / confirmed / in_progress
            Sanctum::actingAs($receptionist);
            foreach (['pending', 'confirmed', 'in_progress'] as $status) {
                ServiceOrder::whereKey($order['id'])->update(['status' => $status]);

                $res = $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
                    'amount'         => $staffPreview['remaining'],
                    'payment_method' => 'cash',
                ])->assertConflict();

                $this->assertStringContainsString($order['order_code'], (string) $res->json('message'));
                $this->assertDatabaseCount('invoices', 0);
                $this->assertDatabaseCount('payments', 0);
                $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
                $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
                $this->assertDatabaseCount('housekeeping_tasks', 0);
                $this->assertFalse((bool) ServiceOrder::findOrFail($order['id'])->is_paid);
            }

            // Chặn trên cả /invoices/{id}/close và /bookings/{id}/check-out khi còn in_progress
            Sanctum::actingAs($billing);
            $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
                'checkout_time' => '2026-11-11 11:00:00',
            ])->assertOk()->json('data');
            $this->postJson("/api/invoices/{$invoice['id']}/pay", [
                'amount'           => $invoice['total_amount'],
                'payment_method'   => 'cash',
                'transaction_code' => 'TX-UNFIN-1',
            ])->assertOk();

            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertConflict();
            Sanctum::actingAs($receptionist);
            $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
            $this->assertDatabaseCount('housekeeping_tasks', 0);
            $this->assertFalse((bool) ServiceOrder::findOrFail($order['id'])->is_paid);

            // Chuyển sang delivered -> checkout thành công
            ServiceOrder::whereKey($order['id'])->update(['status' => 'delivered']);
            Sanctum::actingAs($billing);
            $this->postJson("/api/invoices/{$invoice['id']}/close")->assertOk();

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_out']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'dirty']);
            $this->assertDatabaseCount('housekeeping_tasks', 1);
            $this->assertTrue((bool) ServiceOrder::findOrFail($order['id'])->is_paid);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_billing_atomic_checkout_rolls_back_payment_and_invoice_when_service_order_blocks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $billing = $this->createUser('billing');
            $room = $this->createRoom('408', 500000);
            $service = Service::create(['name' => 'Nuoc suoi', 'price' => 50000, 'is_available' => true]);

            Sanctum::actingAs($receptionist);
            $bookingId = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Billing Atomic',
                'guest_phone'    => '0908889999',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-11',
            ])->assertCreated()->json('data.id');

            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

            $order = $this->postJson('/api/staff/service-orders', [
                'booking_id'     => $bookingId,
                'room_id'        => $room->id,
                'charge_to_room' => true,
                'items'          => [['service_id' => $service->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');

            Sanctum::actingAs($billing);
            $preview = $this->getJson("/api/bookings/{$bookingId}/invoice/preview")->assertOk()->json('data');
            $this->assertCount(1, $preview['blocking_service_orders']);

            // Thu ngân bấm "Thanh toán & Check-out" -> gọi 1 request atomic, bị chặn 409 và không ghi payment/invoice
            $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
                'amount'         => $preview['charges']['total_amount'],
                'payment_method' => 'cash',
            ])->assertConflict();

            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
            $this->assertDatabaseCount('housekeeping_tasks', 0);

            // Sau khi giao xong dịch vụ, thu ngân checkout thành công trong 1 request
            ServiceOrder::whereKey($order['id'])->update(['status' => 'delivered']);
            $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
                'amount'         => $preview['charges']['total_amount'],
                'payment_method' => 'cash',
            ])->assertOk()->assertJsonPath('data.status', 'paid');

            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('invoices', 1);
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_out']);
            $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'dirty']);
            $this->assertDatabaseCount('housekeeping_tasks', 1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_staff_and_guest_create_booking_persist_room_nights_consistently(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $receptionist = $this->createUser('receptionist');
            $room = $this->createRoom('409', 500000);

            Sanctum::actingAs($receptionist);
            $staffBooking = $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Staff Nights',
                'guest_phone'    => '0909111222',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-12',
            ])->assertCreated()->json('data');

            $this->assertCount(1, $staffBooking['booking_rooms']);
            $this->assertDatabaseCount('room_nights', 2);
            $this->assertDatabaseHas('room_nights', [
                'booking_room_id' => $staffBooking['booking_rooms'][0]['id'],
                'room_id'         => $room->id,
                'stay_date'       => '2026-11-10',
                'status'          => 'reserved',
            ]);
            $this->assertDatabaseHas('room_nights', [
                'booking_room_id' => $staffBooking['booking_rooms'][0]['id'],
                'room_id'         => $room->id,
                'stay_date'       => '2026-11-11',
                'status'          => 'reserved',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_inactive_room_is_excluded_from_search_booking_update_and_checkin(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $guest = $this->createUser('guest');
            $receptionist = $this->createUser('receptionist');
            $activeRoom = $this->createRoom('410', 500000);
            $inactiveRoom = $this->createRoom('411', 500000);
            $inactiveRoom->update(['is_active' => false]);

            // 1. Tìm phòng trống loại bỏ phòng is_active = false
            $availIds = collect(
                $this->getJson('/api/rooms/available?check_in_date=2026-11-10&check_out_date=2026-11-12')
                    ->assertOk()
                    ->json('data.rooms')
            )->pluck('id')->all();
            $this->assertContains($activeRoom->id, $availIds);
            $this->assertNotContains($inactiveRoom->id, $availIds);

            // 2. Guest và Staff đều bị chặn khi tạo booking với phòng is_active = false
            Sanctum::actingAs($guest);
            $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Inactive Guest',
                'guest_phone'    => '0909222333',
                'room_ids'       => [$inactiveRoom->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-12',
            ])->assertConflict();

            Sanctum::actingAs($receptionist);
            $this->postJson('/api/staff/bookings', [
                'guest_name'     => 'Khach Inactive Staff',
                'guest_phone'    => '0909222333',
                'room_ids'       => [$inactiveRoom->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-12',
            ])->assertConflict();

            // 3. Tạo booking với phòng active -> sửa sang phòng inactive bị chặn 409
            Sanctum::actingAs($guest);
            $bookingId = $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Active',
                'guest_phone'    => '0909333444',
                'room_ids'       => [$activeRoom->id],
                'check_in_date'  => '2026-11-10',
                'check_out_date' => '2026-11-12',
            ])->assertCreated()->json('data.id');

            $this->patchJson("/api/bookings/{$bookingId}", [
                'room_ids' => [$inactiveRoom->id],
            ])->assertConflict();

            // 4. Nếu phòng bị tắt is_active sau khi đặt -> check-in bị chặn 409 trên cả 2 endpoint
            $activeRoom->update(['is_active' => false]);
            Sanctum::actingAs($receptionist);
            $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertConflict();
            $this->postJson("/api/bookings/{$bookingId}/check-in")->assertConflict();
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'confirmed']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_booking_rejects_past_check_in_date_and_preserves_old_data(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $guest = $this->createUser('guest');
            $room = $this->createRoom('412', 500000);

            Sanctum::actingAs($guest);
            $created = $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Past Date',
                'guest_phone'    => '0909444555',
                'room_ids'       => [$room->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-14',
            ])->assertCreated()->json('data');
            $bookingId = $created['id'];

            $this->patchJson("/api/bookings/{$bookingId}", [
                'check_in_date'  => '2026-11-01',
                'check_out_date' => '2026-11-02',
            ])->assertUnprocessable();

            $booking = Booking::findOrFail($bookingId);
            $this->assertSame('2026-11-12', $booking->check_in_date->toDateString());
            $this->assertSame('2026-11-14', $booking->check_out_date->toDateString());
            $this->assertEquals((float) $created['total_room_amount'], (float) $booking->total_room_amount);
            $this->assertDatabaseHas('room_nights', ['room_id' => $room->id, 'stay_date' => '2026-11-12']);
            $this->assertDatabaseMissing('room_nights', ['room_id' => $room->id, 'stay_date' => '2026-11-01']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_create_booking_enforces_total_room_capacity_for_guests(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $guest = $this->createUser('guest');
            $room1 = $this->createRoom('413', 500000); // max_guests = 2
            $room2 = $this->createRoom('414', 500000); // max_guests = 2

            Sanctum::actingAs($guest);
            $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach 4 Nguoi',
                'guest_phone'    => '0909555666',
                'room_ids'       => [$room1->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-13',
                'guests'         => 4,
            ])->assertUnprocessable();

            $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach 4 Nguoi',
                'guest_phone'    => '0909555666',
                'room_ids'       => [$room1->id, $room2->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-13',
                'guests'         => 4,
            ])->assertCreated();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_booking_enforces_stored_guests_and_updated_guests_capacity(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Ho_Chi_Minh'));
        try {
            $guest = $this->createUser('guest');
            $room1 = $this->createRoom('415', 500000); // max_guests = 2
            $room2 = $this->createRoom('416', 500000); // max_guests = 2

            Sanctum::actingAs($guest);
            $bookingId = $this->postJson('/api/bookings', [
                'guest_name'     => 'Khach Sua So Khach',
                'guest_phone'    => '0909666777',
                'room_ids'       => [$room1->id, $room2->id],
                'check_in_date'  => '2026-11-12',
                'check_out_date' => '2026-11-13',
                'guests'         => 4,
            ])->assertCreated()->json('data.id');

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'guests' => 4]);

            // Giảm xuống 1 phòng (sức chứa 2) mà không gửi lại guests -> phải bị chặn 422 theo guests đã lưu
            $this->patchJson("/api/bookings/{$bookingId}", [
                'room_ids' => [$room1->id],
            ])->assertUnprocessable();

            $this->assertDatabaseCount('booking_rooms', 2);

            // Gửi guests: null -> phải trả 422 và giữ nguyên số khách cùng danh sách phòng
            $this->patchJson("/api/bookings/{$bookingId}", [
                'room_ids' => [$room1->id],
                'guests'   => null,
            ])->assertUnprocessable();

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'guests' => 4]);
            $this->assertDatabaseCount('booking_rooms', 2);

            // Gửi riêng guests = 99 mà không đổi phòng/ngày -> phải bị chặn 422 (không thoát sớm)
            $this->patchJson("/api/bookings/{$bookingId}", [
                'guests' => 99,
            ])->assertUnprocessable();

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'guests' => 4]);

            // Cập nhật guests hợp lệ -> lưu thành công
            $this->patchJson("/api/bookings/{$bookingId}", [
                'guests' => 3,
            ])->assertOk()->assertJsonPath('data.guests', 3);

            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'guests' => 3]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_login_rate_limit_throttles_same_account_across_different_ips(): void
    {
        User::create([
            'name'     => 'Rate Limit Target',
            'email'    => 'victim-throttle@example.test',
            'password' => Hash::make('CorrectPass123'),
            'role'     => 'guest',
        ]);

        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
                ->postJson('/api/auth/login', [
                    'email'    => 'victim-throttle@example.test',
                    'password' => 'WrongPassword',
                ])->assertUnauthorized();
        }

        // Lần thứ 11 từ IP mới vẫn bị chặn 429 theo tài khoản
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.11'])
            ->postJson('/api/auth/login', [
                'email'    => 'victim-throttle@example.test',
                'password' => 'WrongPassword',
            ])->assertStatus(429);

        // Tài khoản khác từ cùng IP 10.0.1.11 không bị ảnh hưởng
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.11'])
            ->postJson('/api/auth/login', [
                'email'    => 'other-user@example.test',
                'password' => 'WrongPassword',
            ])->assertUnauthorized();
    }
}
