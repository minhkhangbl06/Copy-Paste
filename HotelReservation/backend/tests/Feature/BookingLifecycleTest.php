<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\HousekeepingTask;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));
    }

    public function test_legacy_checkin_requires_confirmed_deposit_and_available_rooms(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $room = Room::create([
            'room_number'     => '101',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Test Coc',
            'guest_phone'    => '0901234567',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($receptionist);

        // Chưa xác nhận cọc -> bị chặn 409
        $this->postJson("/api/bookings/{$bookingId}/check-in")->assertConflict();
        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'confirmed']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'available']);

        // Xác nhận cọc nhưng phòng đang bẩn -> bị chặn 409
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $room->update(['status' => 'dirty']);
        $this->postJson("/api/bookings/{$bookingId}/check-in")->assertConflict();

        // Phòng sạch -> check-in thành công và cập nhật đồng bộ booking_rooms, room_nights, rooms
        $room->update(['status' => 'available']);
        $this->postJson("/api/bookings/{$bookingId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', 'checked_in');

        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
        $this->assertDatabaseHas('booking_rooms', ['booking_id' => $bookingId, 'status' => 'occupied']);
        $this->assertSame(2, RoomNight::where('room_id', $room->id)->where('status', 'occupied')->count());
    }

    public function test_legacy_checkout_requires_paid_invoice(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = Room::create([
            'room_number'     => '102',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Checkout',
            'guest_phone'    => '0902223333',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/bookings/{$bookingId}/check-in")->assertOk();

        // Chưa có hóa đơn -> bị chặn 409
        $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();
        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);

        // Có hóa đơn nhưng chưa thanh toán đủ -> bị chặn 409
        Sanctum::actingAs($billing);
        $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();

        // Thanh toán đủ -> check-out thành công, phòng dirty, có task housekeeping, giải phóng room_nights
        Sanctum::actingAs($billing);
        $this->postJson("/api/invoices/{$invoice['id']}/pay", [
            'amount'           => $invoice['total_amount'],
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-LC-001',
        ])->assertOk();

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/bookings/{$bookingId}/check-out")
            ->assertOk()
            ->assertJsonPath('data.status', 'checked_out');

        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'dirty']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice['id'], 'status' => 'paid']);
        $this->assertNotNull(Invoice::find($invoice['id'])->closed_at);
        $this->assertSame(1, HousekeepingTask::where('booking_id', $bookingId)->count());
        $this->assertDatabaseCount('room_nights', 0);
    }

    public function test_cannot_cancel_checked_in_checked_out_or_cancelled_booking(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $room = Room::create([
            'room_number'     => '103',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Dang O',
            'guest_phone'    => '0903334444',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/bookings/{$bookingId}/check-in")->assertOk();

        // Guest và Staff đều không được hủy đơn đang checked_in
        Sanctum::actingAs($guest);
        $this->postJson("/api/bookings/{$bookingId}/cancel")->assertConflict();

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/bookings/{$bookingId}/cancel")->assertConflict();

        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
        $this->assertSame(2, RoomNight::where('room_id', $room->id)->count());

        // Không được hủy đơn đã hủy trước đó
        Sanctum::actingAs($guest);
        $pendingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Cho',
            'guest_phone'    => '0904445555',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-20',
            'check_out_date' => '2026-11-22',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/bookings/{$pendingId}/cancel")->assertOk();
        $this->postJson("/api/bookings/{$pendingId}/cancel")->assertConflict();
    }

    public function test_early_checkout_releases_remaining_nights_for_rebooking_while_preserving_invoice_items(): void
    {
        $guestA = User::factory()->create(['role' => 'guest']);
        $guestB = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $housekeeper = User::factory()->create(['role' => 'housekeeping']);

        $room = Room::create([
            'room_number'     => '201',
            'room_type'       => 'Deluxe',
            'price_per_night' => 800000,
            'status'          => 'available',
        ]);

        // Khách A đặt 4 đêm (10 -> 14/11)
        Sanctum::actingAs($guestA);
        $bookingAId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Tra Som',
            'guest_phone'    => '0905556666',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-14',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingAId}/deposit")->assertOk();
        $this->postJson("/api/bookings/{$bookingAId}/check-in")->assertOk();

        // Khách A trả phòng sớm vào ngày 11/11 qua luồng billing -> generate + pay + close
        $this->travelTo(Carbon::parse('2026-11-11 10:00:00'));
        Sanctum::actingAs($billing);
        $invoiceA = $this->postJson("/api/bookings/{$bookingAId}/invoice", [
            'checkout_time' => '2026-11-11 10:00:00',
        ])->assertOk()->json('data');

        $this->postJson("/api/invoices/{$invoiceA['id']}/pay", [
            'amount'           => $invoiceA['total_amount'],
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'TX-LC-002',
        ])->assertOk();
        $this->postJson("/api/invoices/{$invoiceA['id']}/close")->assertOk();

        // Lịch sử giá vẫn còn trong invoice_items (4 đêm), nhưng room_nights đã giải phóng
        $this->assertSame(4, Invoice::findOrFail($invoiceA['id'])->items()->where('item_type', 'room_night')->count());
        $this->assertDatabaseCount('room_nights', 0);

        // Dọn phòng xong -> phòng sẵn sàng
        $task = HousekeepingTask::where('booking_id', $bookingAId)->firstOrFail();
        Sanctum::actingAs($housekeeper);
        $this->patchJson("/api/staff/housekeeping/tasks/{$task->id}", ['status' => 'in_progress'])->assertOk();
        $this->patchJson("/api/staff/housekeeping/tasks/{$task->id}", ['status' => 'done'])->assertOk();

        // Tìm phòng trống 11 -> 14/11 phải thấy phòng 201 và Khách B đặt lại thành công (không bị 409 trùng uq_room_night_slot)
        Sanctum::actingAs($guestB);
        $availableIds = collect(
            $this->getJson('/api/rooms/available?check_in_date=2026-11-11&check_out_date=2026-11-14')
                ->assertOk()
                ->json('data.rooms')
        )->pluck('id')->all();
        $this->assertContains($room->id, $availableIds);

        $bookingB = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Dat Lai',
            'guest_phone'    => '0906667777',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-11',
            'check_out_date' => '2026-11-14',
        ])->assertCreated()->json('data');

        $this->assertSame(3, RoomNight::where('room_id', $room->id)->where('status', 'reserved')->count());
        $this->assertSame('confirmed', Booking::findOrFail($bookingB['id'])->status);
    }

    public function test_cancelling_booking_without_confirmed_deposit_returns_zero_paid_and_zero_refund(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $room = Room::create([
            'room_number'     => '202',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        // Đặt trước hơn 48h (deposit_amount = 500.000, nhưng chưa xác nhận thu cọc)
        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Chua Nop Coc',
            'guest_phone'    => '0907778888',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-20',
            'check_out_date' => '2026-11-22',
        ])->assertCreated()
            ->assertJsonPath('data.deposit_amount', '500000.00')
            ->json('data.id');

        $this->postJson("/api/bookings/{$bookingId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.refund_rate', '100%')
            ->assertJsonPath('data.deposit_paid', 0)
            ->assertJsonPath('data.refund_amount', 0);
    }
}
