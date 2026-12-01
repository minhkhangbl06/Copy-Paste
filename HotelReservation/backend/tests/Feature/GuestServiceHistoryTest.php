<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Room;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GuestServiceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_history_survives_checkout_payment_and_unavailable_service(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->travelTo(now()->setTime(10, 0));
        $guest = User::factory()->create(['role' => 'guest']);
        $staff = User::factory()->create(['role' => 'receptionist']);
        $room = Room::create(['room_number' => 'HISTORY-1', 'room_type' => 'Standard', 'price_per_night' => 500000, 'status' => 'available']);
        $service = Service::create(['name' => 'History coffee', 'price' => 30000, 'unit' => 'cup', 'is_available' => true]);
        Sanctum::actingAs($guest);
        $booking = $this->postJson('/api/bookings', [
            'room_ids' => [$room->id], 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'guest_name' => 'History Guest', 'guest_phone' => '0901234567',
        ])->assertCreated()->json('data');
        $historyUrl = "/api/bookings/{$booking['id']}/service-orders";
        $this->getJson($historyUrl)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($staff);
        $this->postJson("/api/staff/bookings/{$booking['id']}/check-in")->assertOk();
        Sanctum::actingAs($guest);
        $orders = [];
        foreach ([true, false, true] as $chargeToRoom) {
            $orders[] = $this->postJson('/api/service-orders', [
                'booking_id' => $booking['id'], 'room_id' => $room->id,
                'charge_to_room' => $chargeToRoom,
                'items' => [['service_id' => $service->id, 'quantity' => 2]],
            ])->assertCreated()->json('data');
        }
        $this->getJson($historyUrl)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.status', 'pending');
        Sanctum::actingAs($staff);
        foreach ([$orders[0], $orders[1]] as $order) {
            $this->patchJson("/api/service-orders/{$order['id']}/status", ['status' => 'delivered'])->assertOk();
        }
        $this->patchJson("/api/service-orders/{$orders[2]['id']}/status", ['status' => 'cancelled'])->assertOk();
        $this->postJson("/api/service-orders/{$orders[1]['id']}/pay", ['payment_method' => 'cash'])->assertOk();
        $charges = $this->getJson("/api/staff/bookings/{$booking['id']}/checkout")->assertOk()->json('data');
        $this->postJson("/api/staff/bookings/{$booking['id']}/checkout", [
            'amount' => $charges['remaining'], 'payment_method' => 'cash',
        ])->assertOk();
        $this->assertDatabaseHas('bookings', ['id' => $booking['id'], 'status' => 'checked_out']);
        $service->update(['is_available' => false, 'price' => 90000]);
        Sanctum::actingAs($guest);
        $history = $this->getJson($historyUrl)->assertOk()->assertJsonCount(3, 'data');
        $byId = collect($history->json('data'))->keyBy('id');
        $this->assertTrue($byId[$orders[0]['id']]['is_paid']);
        $this->assertTrue($byId[$orders[0]['id']]['charge_to_room']);
        $this->assertTrue($byId[$orders[1]['id']]['is_paid']);
        $this->assertFalse($byId[$orders[1]['id']]['charge_to_room']);
        $this->assertSame('cancelled', $byId[$orders[2]['id']]['status']);
        $this->assertSame('History coffee', $byId[$orders[0]['id']]['items'][0]['service']['name']);
        $this->assertSame('cup', $byId[$orders[0]['id']]['items'][0]['service']['unit']);
        $this->assertEquals(30000, $byId[$orders[0]['id']]['items'][0]['unit_price']);
        $this->assertEquals(60000, $byId[$orders[0]['id']]['total_amount']);
        $this->assertSame($room->room_number, $byId[$orders[0]['id']]['room']['room_number']);
        $this->assertArrayNotHasKey('payments', $byId[$orders[0]['id']]);
        $this->assertEqualsCanonicalizing(array_column($orders, 'id'), $byId->keys()->all());
        $this->postJson('/api/service-orders', [
            'booking_id' => $booking['id'], 'room_id' => $room->id,
            'items' => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertConflict();
    }

    public function test_guest_cannot_read_another_booking_or_the_staff_order_list(): void
    {
        $owner = User::factory()->create(['role' => 'guest']);
        $other = User::factory()->create(['role' => 'guest']);
        $booking = $this->booking($owner);
        Sanctum::actingAs($other);
        $this->getJson("/api/bookings/{$booking->id}/service-orders?user_id={$other->id}")->assertForbidden();
        $this->getJson('/api/service-orders')->assertForbidden();
        Sanctum::actingAs($owner);
        $this->getJson("/api/bookings/{$booking->id}/service-orders")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/bookings/999999/service-orders')->assertNotFound();
        $booking->update(['status' => 'cancelled']);
        $this->getJson("/api/bookings/{$booking->id}/service-orders")->assertOk();
    }

    public function test_history_requires_authentication_active_account_and_allowed_role(): void
    {
        $owner = User::factory()->create(['role' => 'guest']);
        $booking = $this->booking($owner);
        $url = "/api/bookings/{$booking->id}/service-orders";
        $this->getJson($url)->assertUnauthorized();
        foreach (['housekeeping', 'billing'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson($url)->assertForbidden();
        }
        foreach (['receptionist', 'admin', 'manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson($url)->assertOk();
        }
        $owner->update(['status' => 'BLOCKED']);
        Sanctum::actingAs($owner);
        $this->getJson($url)->assertForbidden();
    }

    private function booking(User $owner): Booking
    {
        return Booking::create([
            'booking_code' => 'BK-HISTORY-' . $owner->id, 'user_id' => $owner->id,
            'guest_name' => 'History Guest', 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'status' => 'checked_out', 'total_room_amount' => 500000,
        ]);
    }
}
