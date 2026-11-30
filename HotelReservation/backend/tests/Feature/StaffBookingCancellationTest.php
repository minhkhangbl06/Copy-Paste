<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffBookingCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_cancellation_is_persisted_in_staff_and_guest_lists(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));
        $guest = User::factory()->create(['role' => 'guest']);
        $staff = User::factory()->create(['role' => 'receptionist']);
        $otherGuest = User::factory()->create(['role' => 'guest']);
        $room = Room::create([
            'room_number' => 'CANCEL-TEST', 'room_type' => 'Standard',
            'price_per_night' => 500000, 'status' => 'available',
        ]);

        Sanctum::actingAs($guest);
        $id = $this->postJson('/api/bookings', [
            'guest_name' => 'Isolated Cancellation Test', 'guest_phone' => '0901234567',
            'room_ids' => [$room->id], 'check_in_date' => '2026-11-20', 'check_out_date' => '2026-11-22',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($staff);
        $this->postJson("/api/bookings/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.deposit_paid', 0)->assertJsonPath('data.refund_amount', 0);
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('booking_rooms', ['booking_id' => $id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('room_nights', 0);
        $this->getJson('/api/bookings')->assertOk()->assertJsonPath('data.0.status', 'cancelled');

        Sanctum::actingAs($guest);
        $this->getJson('/api/bookings')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'cancelled');
        $this->getJson("/api/bookings/{$id}")->assertOk()->assertJsonPath('data.status', 'cancelled');
        Sanctum::actingAs($otherGuest);
        $this->getJson('/api/bookings')->assertOk()->assertJsonCount(0, 'data');
    }
}
