<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffMultiServiceOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_creates_one_order_with_all_items_for_one_room_and_reads_it_back(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Sanctum::actingAs(User::factory()->create(['role' => 'receptionist']));
        $rooms = collect(['MULTI-1', 'MULTI-2', 'MULTI-OTHER'])->map(fn ($number) => Room::create([
            'room_number' => $number,
            'room_type' => 'Standard',
            'price_per_night' => 500000,
            'status' => 'available',
        ]));
        $booking = $this->postJson('/api/staff/bookings', [
            'room_ids' => [$rooms[0]->id, $rooms[1]->id],
            'guest_name' => 'Isolated multi-service guest',
            'guest_phone' => '0901234567',
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data');
        $this->postJson("/api/staff/bookings/{$booking['id']}/check-in")->assertOk();
        $services = collect([
            ['name' => 'Laundry', 'price' => 50000, 'is_available' => true],
            ['name' => 'Coffee', 'price' => 30000, 'is_available' => true],
        ])->map(fn ($attributes) => Service::create($attributes));
        $payload = [
            'booking_id' => $booking['id'],
            'room_id' => $rooms[1]->id,
            'items' => [
                ['service_id' => $services[0]->id, 'quantity' => 3],
                ['service_id' => $services[1]->id, 'quantity' => 2],
            ],
            'charge_to_room' => true,
        ];
        foreach ([[], [['service_id' => $services[0]->id, 'quantity' => 0]], [['service_id' => $services[0]->id, 'quantity' => 1.5]]] as $items) {
            $this->postJson('/api/staff/service-orders', array_replace($payload, ['items' => $items]))->assertUnprocessable();
        }
        $this->postJson('/api/staff/service-orders', array_replace($payload, ['room_id' => $rooms[2]->id]))->assertUnprocessable();
        $services[1]->update(['is_available' => false]);
        $this->postJson('/api/staff/service-orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('service_orders', 0);
        $this->assertDatabaseCount('service_order_items', 0);
        $services[1]->update(['is_available' => true]);

        $order = $this->postJson('/api/staff/service-orders', $payload)->assertCreated()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.booking_id', $booking['id'])
            ->assertJsonPath('data.room_id', $rooms[1]->id)
            ->assertJsonPath('data.booking_room_id', $booking['booking_rooms'][1]['id'])
            ->assertJsonPath('data.items.0.quantity', 3)
            ->assertJsonPath('data.items.1.quantity', 2)
            ->json('data');
        $this->assertStringStartsWith('SO-', $order['order_code']);
        $this->assertEquals(210000, $order['total_amount']);
        $this->assertDatabaseCount('service_orders', 1);
        $this->assertDatabaseCount('service_order_items', 2);
        $this->assertEquals(210000, ServiceOrder::findOrFail($order['id'])->items()->sum('subtotal'));
        $this->getJson('/api/service-orders')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_code', $order['order_code'])
            ->assertJsonPath('data.0.booking.booking_code', $booking['booking_code'])
            ->assertJsonPath('data.0.room.room_number', 'MULTI-2')
            ->assertJsonCount(2, 'data.0.items')
            ->assertJsonPath('data.0.items.0.service.name', 'Laundry')
            ->assertJsonPath('data.0.items.1.service.name', 'Coffee');
    }
}
