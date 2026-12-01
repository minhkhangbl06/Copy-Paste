<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));
    }

    public function test_unconfirmed_deposit_is_never_deducted_on_preview_or_invoice(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('101', 500000);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Chua Coc',
            'guest_phone'    => '0901112222',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($billing);
        $this->getJson("/api/bookings/{$bookingId}/invoice/preview")
            ->assertOk()
            ->assertJsonPath('data.charges.deposit_deducted', 0);

        $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->assertJsonPath('data.deposit_deducted', '0.00');

        // Sau khi xác nhận thu cọc và tạo lại hóa đơn chưa thanh toán -> mới khấu trừ cọc
        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();

        Sanctum::actingAs($billing);
        $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->assertJsonPath('data.deposit_deducted', '500000.00');
    }

    public function test_late_checkout_for_multi_room_booking_sums_all_rooms_and_uses_hotel_timezone(): void
    {
        $this->assertSame('Asia/Ho_Chi_Minh', config('app.timezone'));

        $guest = User::factory()->create(['role' => 'guest']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('201', 500000);
        $room2 = $this->createRoom('202', 500000);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Hai Phong',
            'guest_phone'    => '0902223333',
            'room_ids'       => [$room1->id, $room2->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($billing);
        // 16:00 giờ Việt Nam (50% của 1.000.000 = 500.000)
        $this->postJson("/api/bookings/{$bookingId}/late-checkout", [
            'checkout_time' => '2026-11-12 16:00:00',
        ])->assertOk()
            ->assertJsonPath('result.is_late', true)
            ->assertJsonPath('result.fee_rate', 0.5)
            ->assertJsonPath('result.late_fee', 500000);

        // Truyền mốc UTC tương ứng 16:00+07:00 (09:00Z) phải ra cùng kết quả 500.000
        $this->postJson("/api/bookings/{$bookingId}/late-checkout", [
            'checkout_time' => '2026-11-12T09:00:00Z',
        ])->assertOk()
            ->assertJsonPath('result.is_late', true)
            ->assertJsonPath('result.fee_rate', 0.5)
            ->assertJsonPath('result.late_fee', 500000);
    }

    public function test_staff_checkout_recalculates_late_service_orders_and_persists_invoice_items(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('301', 500000);
        $room2 = $this->createRoom('302', 500000);
        $service = Service::create([
            'name'         => 'Com Ga',
            'price'        => 100000,
            'is_available' => true,
        ]);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Them Dich Vu',
            'guest_phone'    => '0903334444',
            'room_ids'       => [$room1->id, $room2->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        // Xuất hóa đơn nháp trước
        Sanctum::actingAs($billing);
        $initialInvoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');
        $initialTotal = (float) $initialInvoice['total_amount'];

        // Phát sinh thêm dịch vụ 100.000 sau khi đã xuất hóa đơn mở
        Sanctum::actingAs($receptionist);
        $extraOrderId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room2->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        ServiceOrder::whereKey($extraOrderId)->update(['status' => 'delivered']);

        // Thanh toán theo số cũ phải bị chặn 409
        $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => $initialTotal,
            'payment_method' => 'cash',
        ])->assertConflict();

        // Preview và checkout cập nhật đủ tiền dịch vụ mới + lưu đầy đủ invoice_items
        $preview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")->assertOk()->json('data');
        $this->assertEquals(100000.0, (float) $preview['service_charges']);
        $this->assertEquals(round($initialTotal + 108000.0, 2), (float) $preview['remaining']);

        $paidInvoice = $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => $preview['remaining'],
            'payment_method' => 'cash',
        ])->assertOk()->json('data');

        $this->assertEquals(100000.0, (float) $paidInvoice['service_charges']);
        $this->assertSame($initialInvoice['invoice_code'], $paidInvoice['invoice_code']);
        $this->assertDatabaseHas('service_orders', ['id' => $extraOrderId, 'is_paid' => true]);
        $this->assertGreaterThanOrEqual(5, InvoiceItem::where('invoice_id', $paidInvoice['id'])->count());
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id'     => $paidInvoice['id'],
            'item_type'      => 'service',
            'reference_id'   => $extraOrderId,
            'reference_type' => 'service_order',
            'amount'         => 100000,
        ]);
    }

    public function test_staff_checkout_without_prior_invoice_persists_invoice_items(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $room = $this->createRoom('303', 600000);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Staff Direct Checkout',
            'guest_phone'    => '0904445555',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        $preview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")->assertOk()->json('data');
        $invoice = $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => $preview['remaining'],
            'payment_method' => 'cash',
        ])->assertOk()->json('data');

        $this->assertSame(2, InvoiceItem::where('invoice_id', $invoice['id'])->where('item_type', 'room_night')->count());
    }

    public function test_cannot_regenerate_paid_or_closed_invoice_and_payment_is_idempotent(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('401', 500000);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Hoa Don',
            'guest_phone'    => '0905556666',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        Sanctum::actingAs($billing);
        $first = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');

        // Sinh lại khi chưa thanh toán -> giữ nguyên invoice_code
        $recalculated = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:30:00',
        ])->assertOk()->json('data');
        $this->assertSame($first['invoice_code'], $recalculated['invoice_code']);

        // Thanh toán một phần với transaction_code -> vẫn cho phép cập nhật lại hóa đơn khi chưa đóng, giữ nguyên khoản thu
        $this->postJson("/api/invoices/{$first['id']}/pay", [
            'amount'           => 200000,
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'TX-PARTIAL-001',
        ])->assertOk();

        $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:45:00',
        ])->assertOk()
          ->assertJsonPath('data.status', 'partially_paid');

        // Gửi lại cùng transaction_code -> idempotent 200, không tạo thêm payment
        $this->postJson("/api/invoices/{$first['id']}/pay", [
            'amount'           => 200000,
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'TX-PARTIAL-001',
        ])->assertOk();
        $this->assertSame(1, Payment::where('invoice_id', $first['id'])->count());

        // Thanh toán vượt số dư -> 422
        $remaining = round((float) $first['total_amount'] - 200000, 2);
        $this->postJson("/api/invoices/{$first['id']}/pay", [
            'amount'           => $remaining + 50000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-OVERPAY-001',
        ])->assertUnprocessable();

        // Thanh toán đủ phần còn lại
        $this->postJson("/api/invoices/{$first['id']}/pay", [
            'amount'           => $remaining,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-FINAL-001',
        ])->assertOk()->assertJsonPath('data.invoice.status', 'paid');

        // Gửi thêm thanh toán (khác mã) khi đã trả đủ -> bị chặn 409
        $this->postJson("/api/invoices/{$first['id']}/pay", [
            'amount'           => 10000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-EXTRA-001',
        ])->assertConflict();
        $this->assertSame(2, Payment::where('invoice_id', $first['id'])->count());

        // Đóng hóa đơn -> không thể sinh lại hóa đơn
        $this->postJson("/api/invoices/{$first['id']}/close")->assertOk();
        $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:50:00',
        ])->assertConflict();
    }

    public function test_cannot_close_invoice_or_checkout_when_unbilled_service_order_exists(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('402', 500000);
        $service = Service::create(['name' => 'Water', 'price' => 100000, 'is_available' => true]);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Snapshot',
            'guest_phone'    => '0906667777',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        // Xuất hóa đơn trước khi phát sinh thêm đơn dịch vụ mới
        Sanctum::actingAs($billing);
        $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');

        // Phát sinh thêm dịch vụ 100.000 sau khi đã xuất hóa đơn
        Sanctum::actingAs($receptionist);
        $unbilledOrderId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        ServiceOrder::whereKey($unbilledOrderId)->update(['status' => 'delivered']);

        // Thu tiền theo hóa đơn cũ khi có dịch vụ mới chưa cập nhật -> bị chặn 409
        Sanctum::actingAs($billing);
        $this->postJson("/api/invoices/{$invoice['id']}/pay", [
            'amount'           => $invoice['total_amount'],
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SNAP-001',
        ])->assertConflict();

        // Cả /invoices/{id}/close và /bookings/{id}/check-out đều phải bị chặn 409 vì còn dịch vụ chưa tính tiền và chưa thu đủ
        $this->postJson("/api/invoices/{$invoice['id']}/close")->assertStatus(422);

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();

        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_in']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'occupied']);
        $this->assertNull(Invoice::findOrFail($invoice['id'])->closed_at);
        $this->assertFalse((bool) ServiceOrder::findOrFail($unbilledOrderId)->is_paid);

        // Cập nhật và thu phần thiếu qua Staff checkout -> hoàn tất và đánh dấu dịch vụ đã trả
        $preview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")->assertOk()->json('data');
        $this->assertEquals((float) $invoice['total_amount'] + 108000.0, (float) $preview['remaining']);

        $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => $preview['remaining'],
            'payment_method' => 'cash',
        ])->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_out']);
        $this->assertTrue((bool) ServiceOrder::findOrFail($unbilledOrderId)->is_paid);
        $this->assertNotNull(Invoice::findOrFail($invoice['id'])->closed_at);
    }

    public function test_early_invoice_generation_does_not_freeze_actual_checkout_at_for_late_checkout(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('403', 500000);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Tra Muon',
            'guest_phone'    => '0907778888',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        // Xuất hóa đơn sớm lúc 11:00 -> late_checkout_fee = 0 và actual_checkout_at phải vẫn là null
        $this->travelTo(Carbon::parse('2026-11-12 11:00:00'));
        Sanctum::actingAs($billing);
        $earlyInvoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()
            ->assertJsonPath('data.late_checkout_fee', '0.00')
            ->json('data');

        $this->assertNull(Booking::findOrFail($bookingId)->actual_checkout_at);
        $this->assertNotNull($earlyInvoice['quoted_checkout_at']);

        // Thanh toán theo hóa đơn 11:00, nhưng đến 16:00 khách mới thực sự trả phòng
        $this->postJson("/api/invoices/{$earlyInvoice['id']}/pay", [
            'amount'           => $earlyInvoice['total_amount'],
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-EARLY-001',
        ])->assertOk();

        $this->travelTo(Carbon::parse('2026-11-12 16:00:00'));

        // Preview Staff phải tính phụ thu 250.000 của mốc 16:00, không dùng lại mốc 11:00
        Sanctum::actingAs($receptionist);
        $preview = $this->getJson("/api/staff/bookings/{$bookingId}/checkout")
            ->assertOk()
            ->assertJsonPath('data.late_checkout_fee', 250000)
            ->json('data');
        $this->assertEquals(270000.0, (float) $preview['remaining']);

        // Đóng hóa đơn hoặc checkout cũ theo số tiền 11:00 bị chặn 409 vì quá giờ
        Sanctum::actingAs($billing);
        $this->postJson("/api/invoices/{$earlyInvoice['id']}/close")->assertConflict();

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/bookings/{$bookingId}/check-out")->assertConflict();
        $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => 0,
            'payment_method' => 'cash',
        ])->assertConflict();

        // Thu đủ phụ thu trả muộn 270.000 qua Staff checkout -> hoàn tất và ghi actual_checkout_at lúc 16:00
        $finalInvoice = $this->postJson("/api/staff/bookings/{$bookingId}/checkout", [
            'amount'         => $preview['remaining'],
            'payment_method' => 'cash',
        ])->assertOk()->json('data');

        $this->assertEquals(250000.0, (float) $finalInvoice['late_checkout_fee']);
        $this->assertSame(
            '2026-11-12 16:00:00',
            Booking::findOrFail($bookingId)->actual_checkout_at->format('Y-m-d H:i:s')
        );
    }

    public function test_updating_booking_notes_or_rooms_never_inflates_confirmed_deposit_paid_amount(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('404', 500000);
        $room2 = $this->createRoom('405', 1000000);

        // Đặt 2 đêm phòng 404 (tổng 1.000.000, cọc yêu cầu 500.000)
        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Sua Don',
            'guest_phone'    => '0908889999',
            'room_ids'       => [$room1->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        // Thu cọc 500.000
        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")
            ->assertOk()
            ->assertJsonPath('data.deposit_paid_amount', '500000.00');

        // Giá phòng trong catalog tăng lên 1.000.000, khách chỉ sửa ghi chú -> giữ nguyên giá chốt và cọc 500.000
        $room1->update(['price_per_night' => 1000000]);

        Sanctum::actingAs($guest);
        $this->patchJson("/api/bookings/{$bookingId}", [
            'notes' => 'Xin phong yen tinh',
        ])->assertOk()
            ->assertJsonPath('data.total_room_amount', '1000000.00')
            ->assertJsonPath('data.deposit_amount', '500000.00')
            ->assertJsonPath('data.deposit_paid_amount', '500000.00')
            ->assertJsonPath('data.notes', 'Xin phong yen tinh');

        // Đổi sang phòng đắt hơn (phòng 405: 2.000.000, cọc yêu cầu 1.000.000) -> thực nhận vẫn chỉ là 500.000
        $this->patchJson("/api/bookings/{$bookingId}", [
            'room_ids' => [$room2->id],
        ])->assertOk()
            ->assertJsonPath('data.total_room_amount', '2000000.00')
            ->assertJsonPath('data.deposit_amount', '1000000.00')
            ->assertJsonPath('data.deposit_paid_amount', '500000.00')
            ->assertJsonPath('data.deposit_status', 'partially_paid');

        // Hóa đơn chỉ được khấu trừ đúng 500.000 đã thực nhận, không được khấu trừ 1.000.000
        Sanctum::actingAs($billing);
        $this->getJson("/api/bookings/{$bookingId}/invoice/preview")
            ->assertOk()
            ->assertJsonPath('data.charges.deposit_deducted', 500000);

        // Chưa thu đủ phần cọc mới 1.000.000 -> lễ tân chưa được check-in
        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertConflict();

        // Xác nhận thu nốt phần cọc mới -> deposit_paid_amount = 1.000.000 -> check-in thành công
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")
            ->assertOk()
            ->assertJsonPath('data.deposit_paid_amount', '1000000.00')
            ->assertJsonPath('data.deposit_status', 'paid');
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();
    }

    public function test_deposit_migration_never_infers_confirmation_and_exports_reconciliation_list(): void
    {
        $room1 = $this->createRoom('406', 500000);
        $room2 = $this->createRoom('407', 500000);

        // Đơn cũ đã checked_in và có hóa đơn trừ cọc, nhưng không có chứng từ deposit_received_at
        $unconfirmedBooking = Booking::create([
            'booking_code'        => 'BK-LEGACY-UNCONFIRMED',
            'room_id'             => $room1->id,
            'guest_name'          => 'Legacy Unconfirmed',
            'guest_phone'         => '0901111111',
            'check_in_date'       => '2026-11-01',
            'check_out_date'      => '2026-11-03',
            'total_room_amount'   => 1000000,
            'deposit_amount'      => 500000,
            'deposit_paid_amount' => 0,
            'deposit_received_at' => null,
            'status'              => 'checked_in',
        ]);
        Invoice::create([
            'invoice_code'     => 'INV-LEGACY-01',
            'booking_id'       => $unconfirmedBooking->id,
            'room_charges'     => 1000000,
            'deposit_deducted' => 500000,
            'total_amount'     => 500000,
            'status'           => 'paid',
        ]);

        // Đơn có chứng từ deposit_received_at rõ ràng -> phải được chuyển deposit_paid_amount và không nằm trong danh sách đối soát
        $confirmedBooking = Booking::create([
            'booking_code'        => 'BK-LEGACY-CONFIRMED',
            'room_id'             => $room2->id,
            'guest_name'          => 'Legacy Confirmed',
            'guest_phone'         => '0902222222',
            'check_in_date'       => '2026-11-01',
            'check_out_date'      => '2026-11-03',
            'total_room_amount'   => 1000000,
            'deposit_amount'      => 500000,
            'deposit_paid_amount' => 0,
            'deposit_received_at' => now(),
            'status'              => 'checked_in',
        ]);

        $migration1 = require database_path('migrations/2026_11_27_000001_backfill_deposit_and_payment_transaction_code.php');
        $migration1->down();
        $migration1->up();

        $migration3 = require database_path('migrations/2026_11_27_000003_add_deposit_paid_amount_to_bookings.php');
        $migration3->down();
        $migration3->up();

        $unconfirmedFresh = Booking::findOrFail($unconfirmedBooking->id);
        $this->assertNull($unconfirmedFresh->deposit_received_at);
        $this->assertSame('0.00', $unconfirmedFresh->deposit_paid_amount);

        $confirmedFresh = Booking::findOrFail($confirmedBooking->id);
        $this->assertNotNull($confirmedFresh->deposit_received_at);
        $this->assertSame('500000.00', $confirmedFresh->deposit_paid_amount);

        $exitCode = Artisan::call('bookings:reconcile-deposits', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $reconciliation = json_decode(Artisan::output(), true);
        $this->assertCount(1, $reconciliation);
        $this->assertSame('BK-LEGACY-UNCONFIRMED', $reconciliation[0]['booking_code']);
        $this->assertSame('INV-LEGACY-01', $reconciliation[0]['invoice_code']);
        $this->assertNull(DB::table('bookings')->where('id', $unconfirmedBooking->id)->value('deposit_received_at'));
    }

    public function test_payment_requires_transaction_code_and_rejects_mismatched_replay(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('701', 500000);
        $room2 = $this->createRoom('702', 500000);

        Sanctum::actingAs($receptionist);
        $booking1 = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Thanh Toan 1',
            'guest_phone'    => '0907017010',
            'room_ids'       => [$room1->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $booking2 = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Thanh Toan 2',
            'guest_phone'    => '0907027020',
            'room_ids'       => [$room2->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/staff/bookings/{$booking1}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$booking2}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$booking1}/check-in")->assertOk();
        $this->postJson("/api/staff/bookings/{$booking2}/check-in")->assertOk();

        Sanctum::actingAs($billing);
        $invoice1 = $this->postJson("/api/bookings/{$booking1}/invoice")->assertOk()->json('data');
        $invoice2 = $this->postJson("/api/bookings/{$booking2}/invoice")->assertOk()->json('data');

        // Thiếu hoặc rỗng transaction_code -> 422
        $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'         => 100000,
            'payment_method' => 'cash',
        ])->assertUnprocessable();

        $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => '   ',
        ])->assertUnprocessable();

        // Thanh toán một phần lần đầu -> 200
        $firstPay = $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-PARTIAL-IDEMP-01',
        ])->assertOk();
        $firstPay->assertJsonPath('data.invoice.status', 'partially_paid');
        $this->assertCount(1, $firstPay->json('data.invoice.payments'));
        $this->assertEquals(100000, (float) $firstPay->json('data.new_payment.amount'));

        // Gửi lại đúng cùng request thanh toán một phần -> idempotent 200, không tạo Payment thứ hai
        $replayPay = $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-PARTIAL-IDEMP-01',
        ])->assertOk();
        $replayPay->assertJsonPath('data.invoice.status', 'partially_paid');
        $this->assertCount(1, $replayPay->json('data.invoice.payments'));
        $this->assertEquals(100000, (float) $replayPay->json('data.new_payment.amount'));
        $this->assertSame(1, Payment::where('transaction_code', 'TX-PARTIAL-IDEMP-01')->count());
        $this->assertEquals(100000, (float) Payment::where('invoice_id', $invoice1['id'])->sum('amount'));

        // Dùng lại transaction_code nhưng khác amount -> 409
        $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'           => 150000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-PARTIAL-IDEMP-01',
        ])->assertStatus(409);

        // Dùng lại transaction_code nhưng khác payment_method -> 409
        $this->postJson("/api/invoices/{$invoice1['id']}/pay", [
            'amount'           => 100000,
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'TX-PARTIAL-IDEMP-01',
        ])->assertStatus(409);

        // Dùng lại transaction_code cho hóa đơn khác -> 409
        $this->postJson("/api/invoices/{$invoice2['id']}/pay", [
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-PARTIAL-IDEMP-01',
        ])->assertStatus(409);

        $this->assertSame(1, Payment::where('transaction_code', 'TX-PARTIAL-IDEMP-01')->count());
    }

    public function test_delivered_and_cancelled_service_orders_are_terminal_and_cannot_rollback(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $serviceStaff = User::factory()->create(['role' => 'service_staff']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('703', 500000);
        $service = Service::create([
            'name'         => 'Com rang hai san',
            'category'     => 'F&B',
            'price'        => 120000,
            'is_available' => true,
        ]);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Dich Vu',
            'guest_phone'    => '0907037030',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        $order1Id = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $order2Id = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($serviceStaff);
        // Không cho phép lùi trạng thái trong quá trình phục vụ
        $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => 'confirmed'])->assertOk();
        $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => 'pending'])->assertUnprocessable();
        $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => 'in_progress'])->assertOk();
        $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => 'confirmed'])->assertUnprocessable();
        $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => 'delivered'])->assertOk();

        // delivered là trạng thái kết thúc: chặn lùi về pending/confirmed/in_progress hoặc hủy trực tiếp
        foreach (['pending', 'confirmed', 'in_progress', 'cancelled', 'delivered'] as $target) {
            $this->patchJson("/api/service-orders/{$order1Id}/status", ['status' => $target])
                ->assertUnprocessable();
        }
        $this->assertSame('delivered', ServiceOrder::findOrFail($order1Id)->status);

        // cancelled cũng là trạng thái kết thúc
        $this->patchJson("/api/service-orders/{$order2Id}/status", ['status' => 'cancelled'])->assertOk();
        foreach (['pending', 'confirmed', 'in_progress', 'delivered', 'cancelled'] as $target) {
            $this->patchJson("/api/service-orders/{$order2Id}/status", ['status' => $target])
                ->assertUnprocessable();
        }
        $this->assertSame('cancelled', ServiceOrder::findOrFail($order2Id)->status);

        // Đơn đã giao vẫn phải nằm trong công nợ của booking
        Sanctum::actingAs($billing);
        $preview = $this->getJson("/api/bookings/{$bookingId}/invoice/preview")->assertOk()->json('data');
        $this->assertEquals(120000, (float) $preview['charges']['service_charges']);
    }

    public function test_post_delivery_adjustment_requires_privileged_role_and_reason_with_audit_log(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $serviceStaff = User::factory()->create(['role' => 'service_staff']);
        $manager = User::factory()->create(['role' => 'manager']);
        $admin = User::factory()->create(['role' => 'admin']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('704', 500000);
        $service = Service::create([
            'name'         => 'Spa 60 phut',
            'category'     => 'Spa',
            'price'        => 300000,
            'is_available' => true,
        ]);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Dieu Chinh',
            'guest_phone'    => '0907047040',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        $pendingOrderId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $deliveredOrderId1 = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $deliveredOrderId2 = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingId,
            'room_id'    => $room->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($serviceStaff);
        $this->patchJson("/api/service-orders/{$deliveredOrderId1}/status", ['status' => 'delivered'])->assertOk();
        $this->patchJson("/api/service-orders/{$deliveredOrderId2}/status", ['status' => 'delivered'])->assertOk();

        // Nhân viên thường không được điều chỉnh sau giao hàng
        $this->postJson("/api/service-orders/{$deliveredOrderId1}/post-delivery-adjustment", [
            'action' => 'cancel',
            'reason' => 'Khach doi y',
        ])->assertForbidden();

        Sanctum::actingAs($receptionist);
        $this->postJson("/api/service-orders/{$deliveredOrderId1}/post-delivery-adjustment", [
            'action' => 'cancel',
            'reason' => 'Khach doi y',
        ])->assertForbidden();

        // Manager/Admin phải nhập lý do hợp lệ và chỉ áp dụng cho đơn đã delivered
        Sanctum::actingAs($manager);
        $this->postJson("/api/service-orders/{$deliveredOrderId1}/post-delivery-adjustment", [
            'action' => 'cancel',
            'reason' => '  ',
        ])->assertUnprocessable();

        $this->postJson("/api/service-orders/{$pendingOrderId}/post-delivery-adjustment", [
            'action' => 'cancel',
            'reason' => 'Don chua giao khong dung duoc thao tac nay',
        ])->assertUnprocessable();

        // Manager giảm giá một phần cho đơn deliveredOrderId1 vì giao chậm
        $this->postJson("/api/service-orders/{$deliveredOrderId1}/post-delivery-adjustment", [
            'action'          => 'adjust_amount',
            'adjusted_amount' => 150000,
            'reason'          => 'Giam 50% do phuc vu tre 40 phut',
        ])->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.total_amount', '150000.00');

        // Admin hủy đơn deliveredOrderId2 kèm lý do
        Sanctum::actingAs($admin);
        $this->postJson("/api/service-orders/{$deliveredOrderId2}/post-delivery-adjustment", [
            'action' => 'cancel',
            'reason' => 'Phuc vu nham mon khach khong su dung',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // Kiểm tra audit_logs lưu đầy đủ lý do cho cả 2 thao tác
        $logs = DB::table('audit_logs')
            ->where('action', 'service_order.post_delivery_adjustment')
            ->orderBy('log_id')
            ->get();
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('Giam 50% do phuc vu tre 40 phut', (string) $logs[0]->new_value);
        $this->assertStringContainsString('Phuc vu nham mon khach khong su dung', (string) $logs[1]->new_value);

        // Kiểm tra preview tính đúng tổng tiền dịch vụ (300k pending + 150k adjusted + 0k cancelled = 450k) và items khớp tổng
        Sanctum::actingAs($billing);
        $preview = $this->getJson("/api/bookings/{$bookingId}/invoice/preview")->assertOk()->json('data');
        $this->assertEquals(450000, (float) $preview['charges']['service_charges']);
        $serviceItemsTotal = collect($preview['invoice_items'] ?? [])
            ->where('item_type', 'service')
            ->sum(fn ($item) => (float) $item['amount']);
        $this->assertEquals(450000, $serviceItemsTotal);
    }

    public function test_invoice_calculation_supports_rate_applied_and_legacy_room_night_columns(): void
    {
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('801', 1000000);
        $room2 = $this->createRoom('802', 1000000);
        $room3 = $this->createRoom('803', 700000);

        $booking = Booking::create([
            'booking_code'        => 'BK-MIXED-SCHEMA',
            'guest_name'          => 'Khach Mixed Schema',
            'guest_phone'         => '0908018010',
            'check_in_date'       => '2026-11-10',
            'check_out_date'      => '2026-11-12',
            'total_room_amount'   => 3400000,
            'deposit_amount'      => 0,
            'deposit_paid_amount' => 0,
            'status'              => 'checked_in',
        ]);

        $br1 = BookingRoom::create([
            'booking_id'        => $booking->id,
            'room_id'           => $room1->id,
            'check_in_date'     => '2026-11-10',
            'check_out_date'    => '2026-11-11',
            'price_per_night'   => 1000000,
            'total_room_amount' => 1000000,
            'status'            => 'occupied',
        ]);
        $br2 = BookingRoom::create([
            'booking_id'        => $booking->id,
            'room_id'           => $room2->id,
            'check_in_date'     => '2026-11-10',
            'check_out_date'    => '2026-11-11',
            'price_per_night'   => 1000000,
            'total_room_amount' => 1000000,
            'status'            => 'occupied',
        ]);
        $br3 = BookingRoom::create([
            'booking_id'        => $booking->id,
            'room_id'           => $room3->id,
            'check_in_date'     => '2026-11-10',
            'check_out_date'    => '2026-11-12',
            'price_per_night'   => 700000,
            'total_room_amount' => 1400000,
            'status'            => 'occupied',
        ]);

        // 1. Đêm đầy đủ cả 3 cột (1.000.000)
        DB::table('room_nights')->insert([
            'booking_room_id' => $br1->id,
            'room_id'         => $room1->id,
            'stay_date'       => '2026-11-10',
            'rate_applied'    => 1000000,
            'rate'            => 1000000,
            'price'           => 1000000,
            'status'          => 'occupied',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // 2. Đêm chỉ ghi theo cột chuẩn rate_applied (price/rate = null, 1.000.000)
        DB::table('room_nights')->insert([
            'booking_room_id' => $br2->id,
            'room_id'         => $room2->id,
            'stay_date'       => '2026-11-10',
            'rate_applied'    => 1000000,
            'rate'            => null,
            'price'           => null,
            'status'          => 'occupied',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // 3. Đêm kiểu cũ chỉ ghi price (rate_applied mặc định 0 trong DB) & chỉ ghi rate
        DB::table('room_nights')->insert([
            [
                'booking_room_id' => $br3->id,
                'room_id'         => $room3->id,
                'stay_date'       => '2026-11-10',
                'rate_applied'    => 0,
                'rate'            => null,
                'price'           => 750000,
                'status'          => 'occupied',
                'created_at'      => now(),
                'updated_at'      => now(),
            ],
            [
                'booking_room_id' => $br3->id,
                'room_id'         => $room3->id,
                'stay_date'       => '2026-11-11',
                'rate_applied'    => 0,
                'rate'            => 650000,
                'price'           => null,
                'status'          => 'occupied',
                'created_at'      => now(),
                'updated_at'      => now(),
            ],
        ]);

        $this->assertEquals(1000000.0, RoomNight::where('booking_room_id', $br2->id)->firstOrFail()->effectiveRate());
        $this->assertEquals(750000.0, RoomNight::where('booking_room_id', $br3->id)->whereDate('stay_date', '2026-11-10')->firstOrFail()->effectiveRate());
        $this->assertEquals(650000.0, RoomNight::where('booking_room_id', $br3->id)->whereDate('stay_date', '2026-11-11')->firstOrFail()->effectiveRate());

        Sanctum::actingAs($billing);
        $preview = $this->getJson("/api/bookings/{$booking->id}/invoice/preview")->assertOk()->json('data');
        $this->assertEquals(3400000.0, (float) $preview['charges']['room_charges']);

        $invoice = $this->postJson("/api/bookings/{$booking->id}/invoice")->assertOk()->json('data');
        $this->assertEquals(3400000.0, (float) $invoice['room_charges']);
    }

    public function test_billing_role_can_list_bookings_preview_pay_and_close_invoice(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room = $this->createRoom('804', 500000);

        Sanctum::actingAs($receptionist);
        $bookingId = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Billing Flow',
            'guest_phone'    => '0908048040',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        // Billing đọc danh sách & chi tiết qua /api/bookings (không bị 403)
        Sanctum::actingAs($billing);
        $this->getJson('/api/bookings')->assertOk()
            ->assertJsonFragment(['id' => $bookingId]);
        $this->getJson("/api/bookings/{$bookingId}/invoice/preview")->assertOk();

        $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice")->assertOk()->json('data');
        $this->postJson("/api/invoices/{$invoice['id']}/pay", [
            'amount'           => round((float) $invoice['total_amount'] / 2, 2),
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-BILL-FLOW-1',
        ])->assertOk();

        // /api/bookings/{id} trả về cả invoice.payments để UI tính chính xác remaining
        $bookingDetail = $this->getJson("/api/bookings/{$bookingId}")->assertOk()->json('data');
        $this->assertCount(1, $bookingDetail['invoice']['payments']);

        $remaining = round((float) $invoice['total_amount'] - round((float) $invoice['total_amount'] / 2, 2), 2);
        $this->postJson("/api/invoices/{$invoice['id']}/pay", [
            'amount'           => $remaining,
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'TX-BILL-FLOW-2',
        ])->assertOk();

        $this->postJson("/api/invoices/{$invoice['id']}/close")->assertOk();
        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'checked_out']);
        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'status' => 'dirty']);
    }

    public function test_update_booking_and_close_invoice_enforce_booking_invoice_room_lock_order(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('901', 500000);
        $room2 = $this->createRoom('902', 700000);

        Sanctum::actingAs($guest);
        $bookingId = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Lock Order',
            'guest_phone'    => '0909019010',
            'room_ids'       => [$room1->id],
            'check_in_date'  => '2026-11-15',
            'check_out_date' => '2026-11-17',
        ])->assertCreated()->json('data.id');

        $txLevelOnBookingLoad = 0;
        $listener = function (Booking $loaded) use (&$txLevelOnBookingLoad, $bookingId): void {
            if ($loaded->id === $bookingId) {
                $txLevelOnBookingLoad = DB::transactionLevel();
            }
        };
        Booking::retrieved($listener);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->patchJson("/api/bookings/{$bookingId}", [
            'room_ids' => [$room2->id],
        ])->assertOk();
        $updateQueries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        $this->assertGreaterThanOrEqual(1, $txLevelOnBookingLoad);

        $firstBookingIdx = collect($updateQueries)->search(fn ($q) => str_contains($q, 'from "bookings"') && str_contains($q, '"id" = ?'));
        $firstInvoiceIdx = collect($updateQueries)->search(fn ($q) => str_contains($q, 'from "invoices"') && str_contains($q, '"booking_id" = ?'));
        $firstRoomIdx = collect($updateQueries)->search(fn ($q) => str_contains($q, 'from "rooms"') && str_contains($q, 'order by "id"'));
        $this->assertIsInt($firstBookingIdx);
        $this->assertIsInt($firstInvoiceIdx);
        $this->assertIsInt($firstRoomIdx);
        $this->assertTrue($firstBookingIdx < $firstInvoiceIdx && $firstInvoiceIdx < $firstRoomIdx);

        // Chuyển sang checked_in (với ngày hiện tại) -> sửa đổi phòng bị từ chối và không làm lệch room_nights
        $this->travelTo(Carbon::parse('2026-11-15 14:00:00'));
        Sanctum::actingAs($receptionist);
        $this->postJson("/api/staff/bookings/{$bookingId}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bookingId}/check-in")->assertOk();

        $roomNightsBefore = DB::table('room_nights')->count();
        Sanctum::actingAs($guest);
        $this->patchJson("/api/bookings/{$bookingId}", [
            'room_ids' => [$room1->id],
        ])->assertStatus(400);
        $this->assertSame($roomNightsBefore, DB::table('room_nights')->count());
        $this->assertDatabaseHas('booking_rooms', ['booking_id' => $bookingId, 'room_id' => $room2->id, 'status' => 'occupied']);

        // Kiểm tra thứ tự khóa booking -> invoice -> rooms trong pay và closeInvoice
        Sanctum::actingAs($billing);
        $invoice = $this->postJson("/api/bookings/{$bookingId}/invoice", [
            'checkout_time' => '2026-11-17 11:00:00',
        ])->assertOk()->json('data');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson("/api/invoices/{$invoice['id']}/pay", [
            'amount'           => $invoice['total_amount'],
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-LOCK-PAY-1',
        ])->assertOk();
        $payQueries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        $payBookingIdx = collect($payQueries)->search(fn ($q) => str_contains($q, 'from "bookings"') && str_contains($q, '"id" = ?'));
        $payInvoiceIdx = collect($payQueries)->search(fn ($q) => str_contains($q, 'from "invoices"') && str_contains($q, '"id" = ?') && !str_contains($q, 'select "id", "booking_id"'));
        $this->assertIsInt($payBookingIdx);
        $this->assertIsInt($payInvoiceIdx);
        $this->assertTrue($payBookingIdx < $payInvoiceIdx);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson("/api/invoices/{$invoice['id']}/close", [
            'checkout_time' => '2026-11-17 11:00:00',
        ])->assertOk();
        $closeQueries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        $closeBookingIdx = collect($closeQueries)->search(fn ($q) => str_contains($q, 'from "bookings"') && str_contains($q, '"id" = ?'));
        $closeInvoiceIdx = collect($closeQueries)->search(fn ($q) => str_contains($q, 'from "invoices"') && str_contains($q, '"id" = ?') && !str_contains($q, 'select "id", "booking_id"'));
        $closeRoomIdx = collect($closeQueries)->search(fn ($q) => str_contains($q, 'from "rooms"') && str_contains($q, 'order by "id"'));
        $this->assertIsInt($closeBookingIdx);
        $this->assertIsInt($closeInvoiceIdx);
        $this->assertIsInt($closeRoomIdx);
        $this->assertTrue($closeBookingIdx < $closeInvoiceIdx && $closeInvoiceIdx < $closeRoomIdx);
    }

    public function test_payment_transaction_code_migration_checks_duplicates_without_deleting_records(): void
    {
        $room = $this->createRoom('903', 500000);
        $booking = Booking::create([
            'booking_code'      => 'BK-DUP-MIG',
            'room_id'           => $room->id,
            'guest_name'        => 'Khach Duplicate Tx',
            'guest_phone'       => '0909039030',
            'check_in_date'     => '2026-11-01',
            'check_out_date'    => '2026-11-03',
            'total_room_amount' => 1000000,
            'deposit_amount'    => 0,
            'status'            => 'checked_in',
        ]);
        $invoice = Invoice::create([
            'invoice_code' => 'INV-DUP-MIG',
            'booking_id'   => $booking->id,
            'room_charges' => 1000000,
            'total_amount' => 1000000,
            'status'       => 'unpaid',
        ]);

        $migration = require database_path('migrations/2026_11_27_000001_backfill_deposit_and_payment_transaction_code.php');
        $migration->down();

        $p1 = Payment::create([
            'invoice_id'       => $invoice->id,
            'amount'           => 300000,
            'payment_method'   => 'cash',
            'transaction_code' => 'DUP-LEGACY-01',
            'status'           => 'success',
        ]);
        $p2 = Payment::create([
            'invoice_id'       => $invoice->id,
            'amount'           => 200000,
            'payment_method'   => 'bank_transfer',
            'transaction_code' => 'DUP-LEGACY-01',
            'status'           => 'success',
        ]);
        // Hai dòng null không được coi là trùng
        Payment::create([
            'invoice_id'       => $invoice->id,
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => null,
            'status'           => 'success',
        ]);
        Payment::create([
            'invoice_id'       => $invoice->id,
            'amount'           => 100000,
            'payment_method'   => 'cash',
            'transaction_code' => null,
            'status'           => 'success',
        ]);

        $exitFail = Artisan::call('payments:reconcile-duplicate-transactions', [
            '--json'               => true,
            '--fail-on-duplicates' => true,
        ]);
        $this->assertSame(1, $exitFail);
        $list = json_decode(Artisan::output(), true);
        $this->assertCount(2, $list);
        $this->assertSame([$p1->id, $p2->id], array_column($list, 'payment_id'));

        $exportPath = storage_path('app/reconcile_duplicate_transaction_codes.json');
        @unlink($exportPath);

        try {
            $migration->up();
            $this->fail('Expected RuntimeException when duplicate transaction_code values exist.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('DUP-LEGACY-01', $e->getMessage());
        }

        // Chứng từ tiền được giữ nguyên hoàn toàn (không tự xóa)
        $this->assertSame(2, Payment::where('transaction_code', 'DUP-LEGACY-01')->count());
        $this->assertFileExists($exportPath);
        $exported = json_decode((string) file_get_contents($exportPath), true);
        $this->assertCount(2, $exported);
        @unlink($exportPath);

        // Sau khi đối soát thủ công -> nâng cấp thành công và tạo chỉ mục duy nhất
        $p2->update(['transaction_code' => 'DUP-LEGACY-02']);
        $exitOk = Artisan::call('payments:reconcile-duplicate-transactions', [
            '--fail-on-duplicates' => true,
        ]);
        $this->assertSame(0, $exitOk);

        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('payments', 'uq_payments_transaction_code'));
    }

    public function test_invoice_syncs_or_blocks_when_billed_service_order_increases_cancels_or_is_paid_separately(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $serviceStaff = User::factory()->create(['role' => 'service_staff']);
        $manager = User::factory()->create(['role' => 'manager']);
        $billing = User::factory()->create(['role' => 'billing']);
        $service = Service::create(['name' => 'Giat ui', 'price' => 100000, 'is_available' => true]);

        // 1. Tăng tiền đơn dịch vụ sau khi xuất hóa đơn
        $room1 = $this->createRoom('904', 500000);
        Sanctum::actingAs($receptionist);
        $bIncrease = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Tang Tien',
            'guest_phone'    => '0909049040',
            'room_ids'       => [$room1->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bIncrease}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bIncrease}/check-in")->assertOk();

        $orderIncId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bIncrease,
            'room_id'    => $room1->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($serviceStaff);
        $this->patchJson("/api/service-orders/{$orderIncId}/status", ['status' => 'delivered'])->assertOk();

        Sanctum::actingAs($billing);
        $invInc = $this->postJson("/api/bookings/{$bIncrease}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');
        // (1.000.000 tiền phòng + 100.000 DV - 500.000 cọc) * 1.08 = 648.000
        $this->assertEquals(648000.0, (float) $invInc['total_amount']);

        Sanctum::actingAs($manager);
        $this->postJson("/api/service-orders/{$orderIncId}/post-delivery-adjustment", [
            'action'          => 'adjust_amount',
            'adjusted_amount' => 200000,
            'reason'          => 'Them mon phat sinh sau giao',
        ])->assertOk();

        // Hóa đơn còn mở tự cập nhật lên 756.000; trả mức cũ 648.000 sẽ chưa đủ để đóng
        Sanctum::actingAs($billing);
        $this->postJson("/api/invoices/{$invInc['id']}/pay", [
            'amount'           => 648000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-INC-OLD',
        ])->assertOk()->assertJsonPath('data.invoice.status', 'partially_paid');

        $this->postJson("/api/invoices/{$invInc['id']}/close")->assertUnprocessable();

        // Đóng chỉ thành công sau khi thu nốt phần chênh lệch 108.000
        $this->postJson("/api/invoices/{$invInc['id']}/pay", [
            'amount'           => 108000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-INC-DIFF',
        ])->assertOk()->assertJsonPath('data.invoice.status', 'paid');
        $this->postJson("/api/invoices/{$invInc['id']}/close", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk();

        // 2. Hủy dịch vụ sau khi xuất hóa đơn (hóa đơn mở tự giảm từ 648.000 về 540.000; không cho thu mức cũ 648.000)
        $room2 = $this->createRoom('905', 500000);
        Sanctum::actingAs($receptionist);
        $bCancel = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Huy DV',
            'guest_phone'    => '0909059050',
            'room_ids'       => [$room2->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bCancel}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bCancel}/check-in")->assertOk();

        $orderCancelId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bCancel,
            'room_id'    => $room2->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($billing);
        $invCancel = $this->postJson("/api/bookings/{$bCancel}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');
        $this->assertEquals(648000.0, (float) $invCancel['total_amount']);

        Sanctum::actingAs($serviceStaff);
        $this->patchJson("/api/service-orders/{$orderCancelId}/status", ['status' => 'cancelled'])->assertOk();

        Sanctum::actingAs($billing);
        $this->postJson("/api/invoices/{$invCancel['id']}/pay", [
            'amount'           => 648000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-CAN-OVERPAY',
        ])->assertUnprocessable();

        $this->postJson("/api/invoices/{$invCancel['id']}/pay", [
            'amount'           => 540000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-CAN-EXACT',
        ])->assertOk();
        $this->postJson("/api/invoices/{$invCancel['id']}/close", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk();

        // 3. Thanh toán riêng đơn dịch vụ đã nằm trong hóa đơn -> cập nhật hóa đơn (không thu trùng), và chặn trả riêng nếu HĐ đã có tiền
        $room3 = $this->createRoom('906', 500000);
        Sanctum::actingAs($receptionist);
        $bSep = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Tra Rieng',
            'guest_phone'    => '0909069060',
            'room_ids'       => [$room3->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$bSep}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$bSep}/check-in")->assertOk();

        $orderSepId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bSep,
            'room_id'    => $room3->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($billing);
        $invSep = $this->postJson("/api/bookings/{$bSep}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');

        // Khách thanh toán riêng đơn dịch vụ 100.000 -> hóa đơn còn mở tự giảm xuống 540.000
        $this->postJson("/api/service-orders/{$orderSepId}/pay", [
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-ORDER-1',
        ])->assertOk();

        $refreshedInv = Invoice::findOrFail($invSep['id']);
        $this->assertEquals(0.0, (float) $refreshedInv->service_charges);
        $this->assertEquals(540000.0, (float) $refreshedInv->total_amount);

        // Thu tiền mức cũ 648.000 -> bị chặn để không thu trùng
        $this->postJson("/api/invoices/{$invSep['id']}/pay", [
            'amount'           => 648000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-INV-OVER',
        ])->assertUnprocessable();

        // Tạo thêm đơn dịch vụ mới rồi sinh lại hóa đơn (tổng 648.000) để kiểm tra lệch DB trực tiếp
        Sanctum::actingAs($receptionist);
        $orderExtraId = $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bSep,
            'room_id'    => $room3->id,
            'items'      => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($billing);
        $invSep = $this->postJson("/api/bookings/{$bSep}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');

        // Giả lập lệch dữ liệu trực tiếp: đơn đã tính trên hóa đơn bị đánh dấu đã trả riêng mà chưa cập nhật hóa đơn
        DB::table('service_orders')->where('id', $orderExtraId)->update([
            'is_paid'        => true,
            'charge_to_room' => false,
        ]);
        $this->postJson("/api/invoices/{$invSep['id']}/pay", [
            'amount'           => 648000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-STALE-DRIFT',
        ])->assertConflict();

        // Nếu hóa đơn đã phát sinh thanh toán trước, không cho trả riêng dịch vụ (chặn 409)
        DB::table('service_orders')->where('id', $orderExtraId)->update([
            'is_paid'        => false,
            'charge_to_room' => true,
        ]);
        $this->postJson("/api/invoices/{$invSep['id']}/pay", [
            'amount'           => 300000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-PART-1',
        ])->assertOk();
        $this->postJson("/api/service-orders/{$orderExtraId}/pay", [
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-BLOCKED',
        ])->assertConflict();

        // Giả lập lệch tăng tiền sau khi đã thu 1 phần -> /pay và /close phải chặn 409 (không cho chốt thiếu tiền)
        DB::table('service_orders')->where('id', $orderExtraId)->update(['total_amount' => 200000]);
        $this->postJson("/api/invoices/{$invSep['id']}/pay", [
            'amount'           => 348000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-PART-2',
        ])->assertConflict();

        // Khôi phục trả đủ phần còn lại 348.000, nhưng nếu thay đổi tổng tiền sau khi status=paid vẫn bị /close chặn 409
        DB::table('service_orders')->where('id', $orderExtraId)->update(['total_amount' => 100000]);
        $this->postJson("/api/invoices/{$invSep['id']}/pay", [
            'amount'           => 348000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SEP-PART-2B',
        ])->assertOk();
        DB::table('service_orders')->where('id', $orderExtraId)->update(['total_amount' => 200000]);
        $this->postJson("/api/invoices/{$invSep['id']}/close", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertConflict();
    }

    public function test_update_nonexistent_booking_returns_404_instead_of_409(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        Sanctum::actingAs($guest);

        $this->patchJson('/api/bookings/999999', [
            'notes' => 'Khong ton tai',
        ])->assertNotFound();
    }

    public function test_preview_and_generate_preserve_saved_other_surcharges_across_unpaid_and_partially_paid_invoices(): void
    {
        $receptionist = User::factory()->create(['role' => 'receptionist']);
        $billing = User::factory()->create(['role' => 'billing']);
        $room1 = $this->createRoom('907', 500000);
        $room2 = $this->createRoom('908', 500000);

        // Case 1: Hóa đơn chưa thanh toán có phụ thu khác 100.000
        Sanctum::actingAs($receptionist);
        $b1 = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Phu Thu 1',
            'guest_phone'    => '0909079070',
            'room_ids'       => [$room1->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$b1}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$b1}/check-in")->assertOk();

        // (1.000.000 phòng + 100.000 phụ thu - 500.000 cọc) * 1.08 = 648.000
        Sanctum::actingAs($billing);
        $inv1 = $this->postJson("/api/bookings/{$b1}/invoice", [
            'checkout_time'    => '2026-11-12 11:00:00',
            'other_surcharges' => 100000,
        ])->assertOk()->json('data');
        $this->assertEquals(648000.0, (float) $inv1['total_amount']);

        // Preview không truyền other_surcharges -> vẫn giữ 100.000 (tổng 648.000)
        $preview1 = $this->getJson("/api/bookings/{$b1}/invoice/preview?checkout_time=2026-11-12+11:00:00")
            ->assertOk()->json('data.charges');
        $this->assertEquals(100000.0, (float) $preview1['other_surcharges']);
        $this->assertEquals(648000.0, (float) $preview1['total_amount']);

        // Generate lại không truyền other_surcharges -> vẫn giữ 100.000 (tổng 648.000)
        $reissued = $this->postJson("/api/bookings/{$b1}/invoice", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk()->json('data');
        $this->assertEquals(100000.0, (float) $reissued['other_surcharges']);
        $this->assertEquals(648000.0, (float) $reissued['total_amount']);

        // Chỉ xóa phụ thu khi gửi rõ other_surcharges = 0
        $cleared = $this->postJson("/api/bookings/{$b1}/invoice", [
            'checkout_time'    => '2026-11-12 11:00:00',
            'other_surcharges' => 0,
        ])->assertOk()->json('data');
        $this->assertEquals(0.0, (float) $cleared['other_surcharges']);
        $this->assertEquals(540000.0, (float) $cleared['total_amount']);

        // Case 2: Hóa đơn đã thu một phần (200.000 / 648.000 -> còn 448.000) có phụ thu 100.000
        Sanctum::actingAs($receptionist);
        $b2 = $this->postJson('/api/staff/bookings', [
            'guest_name'     => 'Khach Phu Thu 2',
            'guest_phone'    => '0909089080',
            'room_ids'       => [$room2->id],
            'check_in_date'  => '2026-11-10',
            'check_out_date' => '2026-11-12',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/staff/bookings/{$b2}/deposit")->assertOk();
        $this->postJson("/api/staff/bookings/{$b2}/check-in")->assertOk();

        Sanctum::actingAs($billing);
        $inv2 = $this->postJson("/api/bookings/{$b2}/invoice", [
            'checkout_time'    => '2026-11-12 11:00:00',
            'other_surcharges' => 100000,
        ])->assertOk()->json('data');

        $this->postJson("/api/invoices/{$inv2['id']}/pay", [
            'amount'           => 200000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SURCH-PART-1',
        ])->assertOk();

        // Preview không truyền other_surcharges -> vẫn ra đúng 648.000 (còn phải thu 448.000, không tụt xuống 340.000)
        $preview2 = $this->getJson("/api/bookings/{$b2}/invoice/preview?checkout_time=2026-11-12+11:00:00")
            ->assertOk()->json('data.charges');
        $this->assertEquals(100000.0, (float) $preview2['other_surcharges']);
        $this->assertEquals(648000.0, (float) $preview2['total_amount']);

        $this->postJson("/api/invoices/{$inv2['id']}/pay", [
            'amount'           => 448000,
            'payment_method'   => 'cash',
            'transaction_code' => 'TX-SURCH-PART-2',
        ])->assertOk();
        $this->postJson("/api/invoices/{$inv2['id']}/close", [
            'checkout_time' => '2026-11-12 11:00:00',
        ])->assertOk();
        $this->assertDatabaseHas('bookings', ['id' => $b2, 'status' => 'checked_out']);
    }

    public function test_rooms_return_string_room_type_and_bookings_serialize_plain_calendar_dates(): void
    {
        $roomType = \App\Models\RoomType::create([
            'name'       => 'Standard Single',
            'base_price' => 500000,
            'max_guests' => 2,
        ]);
        $room = Room::create([
            'room_number'     => '102B',
            'room_type_id'    => $roomType->id,
            'room_type'       => 'Standard Single',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        // GET /api/rooms có with('roomType') vẫn trả room_type dạng chuỗi thay vì [object Object]
        $roomsRes = $this->getJson('/api/rooms')->assertOk();
        $found = collect($roomsRes->json('data'))->firstWhere('id', $room->id);
        $this->assertIsString($found['room_type']);
        $this->assertSame('Standard Single', $found['room_type']);
        $this->assertSame('Standard Single', $found['room_type_detail']['name']);

        // Đặt phòng 27-29/11 trả check_in_date / check_out_date đúng Y-m-d (không bị lùi UTC sang 26-28)
        $guest = User::factory()->create(['role' => 'guest']);
        Sanctum::actingAs($guest);
        $created = $this->postJson('/api/bookings', [
            'guest_name'     => 'Khach Ngay Thang',
            'guest_phone'    => '0901021020',
            'room_ids'       => [$room->id],
            'check_in_date'  => '2026-11-27',
            'check_out_date' => '2026-11-29',
        ])->assertCreated()->json('data');

        $this->assertSame('2026-11-27', $created['check_in_date']);
        $this->assertSame('2026-11-29', $created['check_out_date']);
        $this->assertSame('2026-11-27', $created['booking_rooms'][0]['check_in_date']);
        $this->assertSame('2026-11-29', $created['booking_rooms'][0]['check_out_date']);

        $listed = $this->getJson('/api/bookings')->assertOk()->json('data.0');
        $this->assertSame('2026-11-27', $listed['check_in_date']);
        $this->assertSame('2026-11-29', $listed['check_out_date']);
    }

    private function createRoom(string $roomNumber, float $price): Room
    {
        return Room::create([
            'room_number'     => $roomNumber,
            'room_type'       => 'Deluxe',
            'price_per_night' => $price,
            'status'          => 'available',
        ]);
    }
}
