<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Room;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompletedStayReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/staff/reports/completed-stay-receipts';

    public function test_all_report_roles_receive_identical_verified_totals_without_detail_permissions(): void
    {
        [$booking, $invoice] = $this->stay();
        $booking->update(['deposit_amount' => 999, 'deposit_paid_amount' => '100.25', 'deposit_received_at' => now()]);
        $invoice->update(['deposit_deducted' => '100.25', 'total_amount' => '200.30']);
        $this->payment(['invoice_id' => $invoice->id, 'amount' => '50.10']);
        $this->payment(['invoice_id' => $invoice->id, 'amount' => '150.20']);
        $this->payment(['invoice_id' => $invoice->id, 'amount' => 999, 'status' => 'failed']);
        $order = $this->order($booking, ['total_amount' => '30.45']);
        $this->payment(['service_order_id' => $order->id, 'amount' => '10.20']);
        $this->payment(['service_order_id' => $order->id, 'amount' => '20.25']);
        $roomOrder = $this->order($booking, ['charge_to_room' => true, 'total_amount' => 70]);
        $invoice->items()->create(['item_type' => 'service', 'reference_type' => 'service_order', 'reference_id' => $roomOrder->id, 'description' => 'Room service', 'quantity' => 1, 'unit_price' => 70, 'amount' => 70]);
        $service = Service::create(['name' => 'Test service', 'price' => 10, 'category' => 'food']);
        foreach ([1, 2] as $number) {
            $room = Room::create(['room_number' => 'R'.$number, 'room_type' => 'Deluxe', 'price_per_night' => 100]);
            $booking->bookingRooms()->create(['room_id' => $room->id, 'check_in_date' => '2020-01-01', 'check_out_date' => '2020-01-03', 'price_per_night' => 100]);
            $order->items()->create(['service_id' => $service->id, 'quantity' => 1, 'price_at_order' => 10, 'subtotal' => 10]);
        }
        $this->stay(); // Zero total without payments is valid.
        foreach (['pending', 'confirmed', 'checked_in', 'cancelled'] as $status) {
            [$excluded, $paid] = $this->stay();
            $excluded->update(['status' => $status, 'deposit_paid_amount' => 500, 'deposit_received_at' => now()]);
            $paid->update(['total_amount' => 900]);
            $this->payment(['invoice_id' => $paid->id, 'amount' => 900]);
        }
        $expected = null;
        foreach (['receptionist', 'billing', 'admin', 'manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $data = $this->getJson(self::URL)->assertOk()->json('data');
            $expected ??= $data;
            $this->assertSame($expected, $data);
            if ($role === 'billing') {
                $this->getJson('/api/service-orders')->assertForbidden();
            }
        }
        $this->assertSame('331.00', $expected['verified_total']);
        $this->assertSame(['deposit' => '100.25', 'invoice_payments' => '200.30', 'separate_service_payments' => '30.45'], $expected['breakdown']);
        $this->assertSame(2, $expected['verified_bookings_count']);
        $this->assertSame(0, $expected['reconciliation_bookings_count']);
        $this->assertTrue($expected['complete']);
    }

    public function test_missing_mismatched_and_conflicting_evidence_is_excluded_once_per_booking(): void
    {
        [$booking, $invoice] = $this->stay();
        $invoice->delete();
        [$booking, $invoice] = $this->stay();
        $invoice->update(['closed_at' => null, 'status' => 'unpaid', 'total_amount' => 100]);
        [$booking, $invoice] = $this->stay();
        $invoice->update(['status' => 'partially_paid']);
        [$booking, $invoice] = $this->stay();
        $invoice->update(['closed_at' => null]);
        [$booking, $invoice] = $this->stay();
        $invoice->update(['total_amount' => 100]); // Legacy paid flag proves no receipt.
        [$booking, $invoice] = $this->stay();
        $invoice->update(['total_amount' => 100]);
        $this->payment(['invoice_id' => $invoice->id, 'amount' => 90]);
        [$booking, $invoice] = $this->stay();
        $booking->update(['deposit_received_at' => now(), 'deposit_paid_amount' => 50]);
        [$booking, $invoice] = $this->stay();
        $booking->update(['deposit_paid_amount' => 50]); // Missing receipt timestamp.
        [$booking, $invoice] = $this->stay();
        $this->order($booking); // Paid separate SO, no payment.
        [$booking, $invoice] = $this->stay();
        $order = $this->order($booking);
        $this->payment(['service_order_id' => $order->id, 'amount' => 9]);
        [$booking, $invoice] = $this->stay();
        $order = $this->order($booking);
        $invoice->update(['total_amount' => 10]);
        $this->payment(['invoice_id' => $invoice->id, 'service_order_id' => $order->id, 'amount' => 10]);
        [$booking, $invoice] = $this->stay();
        $order = $this->order($booking, ['charge_to_room' => true]);
        $this->payment(['service_order_id' => $order->id, 'amount' => 10]);
        [$booking, $invoice] = $this->stay();
        $order = $this->order($booking);
        $this->payment(['service_order_id' => $order->id, 'amount' => 10]);
        $invoice->items()->create(['item_type' => 'service', 'reference_type' => 'service_order', 'reference_id' => $order->id, 'description' => 'Double source', 'quantity' => 1, 'unit_price' => 10, 'amount' => 10]);
        [$booking, $invoice] = $this->stay();
        $this->payment(['invoice_id' => $invoice->id, 'amount' => -10]);
        [$booking, $invoice] = $this->stay();
        $invoice->update(['total_amount' => 100]);
        $this->payment(['invoice_id' => $invoice->id, 'amount' => 100]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing']));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.complete', false)
            ->assertJsonPath('data.checked_out_bookings_count', 15)
            ->assertJsonPath('data.reconciliation_bookings_count', 14)
            ->assertJsonPath('data.verified_bookings_count', 1)
            ->assertJsonPath('data.verified_total', '100.00');
    }

    public function test_duplicate_transaction_evidence_in_legacy_data_is_not_counted(): void
    {
        // Simulate pre-constraint data only in the isolated SQLite memory test database.
        Schema::table('payments', fn ($table) => $table->dropUnique('uq_payments_transaction_code'));
        foreach ([1, 2] as $number) {
            [$booking, $invoice] = $this->stay();
            $invoice->update(['total_amount' => 10]);
            $this->payment(['invoice_id' => $invoice->id, 'amount' => 10, 'transaction_code' => 'DUPLICATE']);
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'billing']));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.reconciliation_bookings_count', 2)
            ->assertJsonPath('data.verified_total', '0.00');
    }

    public function test_dual_source_payment_marks_both_bookings_for_reconciliation(): void
    {
        [$first, $invoice] = $this->stay();
        [$second] = $this->stay();
        $order = $this->order($second);
        $invoice->update(['total_amount' => 10]);
        $this->payment(['invoice_id' => $invoice->id, 'service_order_id' => $order->id, 'amount' => 10]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.reconciliation_bookings_count', 2)
            ->assertJsonPath('data.verified_total', '0.00');
    }

    public function test_authentication_active_and_report_roles_are_required(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        foreach (['guest', 'housekeeping', 'service_staff'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson(self::URL)->assertForbidden();
        }
        foreach (['receptionist', 'billing', 'admin', 'manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'status' => 'inactive']));
            $this->getJson(self::URL)->assertForbidden();
        }
    }

    private function stay(): array
    {
        $booking = Booking::create(['booking_code' => 'B-'.Booking::count(), 'guest_name' => 'Test', 'check_in_date' => '2020-01-01', 'check_out_date' => '2020-01-03', 'status' => 'checked_out']);
        $invoice = Invoice::create(['invoice_code' => 'I-'.$booking->id, 'booking_id' => $booking->id, 'status' => 'paid', 'closed_at' => now(), 'total_amount' => 0]);
        return [$booking, $invoice];
    }

    private function order(Booking $booking, array $attributes = []): ServiceOrder
    {
        return ServiceOrder::create(array_merge(['order_code' => 'S-'.ServiceOrder::count(), 'booking_id' => $booking->id, 'total_amount' => 10, 'status' => 'delivered', 'charge_to_room' => false, 'is_paid' => true], $attributes));
    }

    private function payment(array $attributes): Payment
    {
        return Payment::create(array_merge(['status' => 'success', 'payment_method' => 'cash'], $attributes));
    }
}
