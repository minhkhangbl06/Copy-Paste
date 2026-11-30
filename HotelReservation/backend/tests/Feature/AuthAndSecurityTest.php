<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_register_and_receives_token(): void
    {
        $payload = [
            'name'     => 'Khách Thử Nghiệm',
            'email'    => 'testguest@example.com',
            'password' => 'Password@123',
            'phone'    => '0987654321',
        ];

        $response = $this->postJson('/api/auth/register', $payload);

        $response->assertStatus(201)
                 ->assertJsonPath('status', 'success')
                 ->assertJsonPath('data.user.email', 'testguest@example.com')
                 ->assertJsonPath('data.user.role', 'guest');

        $this->assertDatabaseHas('users', [
            'email' => 'testguest@example.com',
            'role'  => 'guest'
        ]);
    }

    public function test_guest_cannot_self_assign_admin_role_on_register(): void
    {
        $payload = [
            'name'     => 'Hacker',
            'email'    => 'hacker@example.com',
            'password' => 'Password@123',
            'role'     => 'admin', 
        ];

        $response = $this->postJson('/api/auth/register', $payload);
        $response->assertStatus(422);
    }

    public function test_login_success_and_logout_revokes_token(): void
    {
        $user = User::create([
            'name'     => 'Nguyễn Văn A',
            'email'    => 'user@example.com',
            'password' => Hash::make('Password@123'),
            'role'     => 'guest',
            'status'   => 'ACTIVE',
        ]);

        $loginResponse = $this->postJson('/api/auth/login', [
            'email'    => 'user@example.com',
            'password' => 'Password@123',
        ]);

        $loginResponse->assertStatus(200)
                      ->assertJsonPath('status', 'success');

        $token = $loginResponse->json('data.access_token');
        $this->assertNotEmpty($token);

        $meResponse = $this->getJson('/api/auth/me', [
            'Authorization' => 'Bearer ' . $token
        ]);
        $meResponse->assertStatus(200)
                   ->assertJsonPath('data.email', 'user@example.com');

        $logoutResponse = $this->postJson('/api/auth/logout', [], [
            'Authorization' => 'Bearer ' . $token
        ]);
        $logoutResponse->assertStatus(204);

        $this->getJson('/api/auth/me', [
            'Authorization' => 'Bearer ' . $token
        ])->assertStatus(401);
    }

    public function test_rbac_denies_guest_from_admin_and_billing_endpoints(): void
    {
        $guest = User::create([
            'name'     => 'Khách',
            'email'    => 'guest123@example.com',
            'password' => Hash::make('Password@123'),
            'role'     => 'guest',
            'status'   => 'ACTIVE',
        ]);

        $token = $guest->createToken('test')->plainTextToken;

        $this->postJson('/api/services', ['name' => 'Fake Service'], [
            'Authorization' => 'Bearer ' . $token
        ])->assertStatus(403);

        $this->postJson('/api/invoices/1/close', [], [
            'Authorization' => 'Bearer ' . $token
        ])->assertStatus(403);
    }

    public function test_unauthenticated_requests_are_rejected_across_protected_endpoints(): void
    {
        $room = Room::create([
            'room_number'     => '101',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        $booking = Booking::create([
            'booking_code'      => 'BK-UNAUTH-01',
            'room_id'           => $room->id,
            'guest_name'        => 'Walk-in Guest',
            'guest_phone'       => '0900000001',
            'check_in_date'     => '2026-12-01',
            'check_out_date'    => '2026-12-03',
            'total_room_amount' => 1000000,
            'status'            => 'confirmed',
        ]);

        $invoice = Invoice::create([
            'invoice_code' => 'INV-UNAUTH-01',
            'booking_id'   => $booking->id,
            'total_amount' => 1000000,
            'status'       => 'unpaid',
        ]);

        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->getJson('/api/bookings')->assertUnauthorized();
        $this->postJson('/api/bookings', [])->assertUnauthorized();
        $this->getJson("/api/bookings/{$booking->id}")->assertUnauthorized();
        $this->patchJson("/api/bookings/{$booking->id}", ['guest_name' => 'No Token'])->assertUnauthorized();
        $this->postJson("/api/bookings/{$booking->id}/cancel")->assertUnauthorized();
        $this->postJson("/api/bookings/{$booking->id}/check-in")->assertUnauthorized();
        $this->postJson("/api/bookings/{$booking->id}/check-out")->assertUnauthorized();
        $this->getJson("/api/bookings/{$booking->id}/invoice/preview")->assertUnauthorized();
        $this->postJson('/api/service-orders', [])->assertUnauthorized();
        $this->getJson('/api/invoices')->assertUnauthorized();
        $this->getJson("/api/invoices/{$invoice->id}")->assertUnauthorized();
        $this->patchJson("/api/rooms/{$room->id}/status", ['status' => 'dirty'])->assertUnauthorized();
    }

    public function test_guest_cannot_access_unowned_booking_or_invoice_while_staff_can(): void
    {
        $guest = User::factory()->create(['role' => 'guest']);
        $staff = User::factory()->create(['role' => 'receptionist']);
        $room = Room::create([
            'room_number'     => '102',
            'room_type'       => 'Standard',
            'price_per_night' => 500000,
            'status'          => 'available',
        ]);

        $walkInBooking = Booking::create([
            'booking_code'      => 'BK-WALKIN-01',
            'user_id'           => null,
            'room_id'           => $room->id,
            'guest_name'        => 'Walk-in',
            'guest_phone'       => '0900000002',
            'check_in_date'     => '2026-12-05',
            'check_out_date'    => '2026-12-07',
            'total_room_amount' => 1000000,
            'status'            => 'confirmed',
        ]);

        $invoice = Invoice::create([
            'invoice_code' => 'INV-WALKIN-01',
            'booking_id'   => $walkInBooking->id,
            'total_amount' => 1000000,
            'status'       => 'unpaid',
        ]);

        $guestHeaders = ['Authorization' => 'Bearer ' . $guest->createToken('g')->plainTextToken];
        $staffHeaders = ['Authorization' => 'Bearer ' . $staff->createToken('s')->plainTextToken];

        $this->getJson('/api/bookings', $guestHeaders)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/bookings/{$walkInBooking->id}", $guestHeaders)->assertForbidden()->assertJsonPath('status', 'error');
        $this->patchJson("/api/bookings/{$walkInBooking->id}", ['guest_name' => 'Hijack'], $guestHeaders)->assertForbidden();
        $this->postJson("/api/bookings/{$walkInBooking->id}/cancel", [], $guestHeaders)->assertForbidden();
        $this->getJson("/api/bookings/{$walkInBooking->id}/invoice/preview", $guestHeaders)->assertForbidden();
        $this->getJson('/api/invoices', $guestHeaders)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/invoices/{$invoice->id}", $guestHeaders)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/bookings/{$walkInBooking->id}", $staffHeaders)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/invoices/{$invoice->id}", $staffHeaders)->assertOk();
    }

    public function test_blocked_account_revokes_tokens_and_rejects_existing_sessions(): void
    {
        $user = User::factory()->create([
            'role'   => 'guest',
            'status' => 'ACTIVE',
        ]);

        $tokenModel = $user->createToken('active-session');
        $token = $tokenModel->plainTextToken;

        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token}"])->assertOk();

        // Khóa qua Eloquent: thu hồi toàn bộ token đang có -> request tiếp theo trả 401
        $user->update(['status' => 'BLOCKED']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->getJson('/api/bookings', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();

        // Trường hợp DB bị cập nhật trực tiếp bỏ qua Eloquent event: middleware vẫn chặn 403 và thu hồi token
        $user->forceFill(['status' => 'ACTIVE'])->saveQuietly();
        $token2 = $user->createToken('direct-db-lock')->plainTextToken;
        DB::table('users')->where('id', $user->id)->update(['status' => 'BLOCKED']);

        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token2}"])->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = User::factory()->create(['role' => 'guest', 'status' => 'ACTIVE']);
        $expiredToken = $user->createToken('expired', ['*'], now()->subMinute())->plainTextToken;

        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$expiredToken}"])->assertUnauthorized();
        $this->getJson('/api/bookings', ['Authorization' => "Bearer {$expiredToken}"])->assertUnauthorized();
    }

    public function test_service_order_enforces_ownership_stay_status_room_relation_and_service_availability(): void
    {
        $guestA = User::factory()->create(['role' => 'guest']);
        $guestB = User::factory()->create(['role' => 'guest']);
        $receptionist = User::factory()->create(['role' => 'receptionist']);

        $roomA = Room::create(['room_number' => '201', 'room_type' => 'Standard', 'price_per_night' => 500000, 'status' => 'occupied']);
        $roomB = Room::create(['room_number' => '202', 'room_type' => 'Standard', 'price_per_night' => 500000, 'status' => 'occupied']);

        $bookingB = Booking::create([
            'booking_code'      => 'BK-SVC-B',
            'user_id'           => $guestB->id,
            'room_id'           => $roomB->id,
            'guest_name'        => 'Guest B',
            'guest_phone'       => '0902222222',
            'check_in_date'     => '2026-12-01',
            'check_out_date'    => '2026-12-03',
            'total_room_amount' => 1000000,
            'status'            => 'checked_in',
        ]);
        $brB = BookingRoom::create([
            'booking_id'        => $bookingB->id,
            'room_id'           => $roomB->id,
            'check_in_date'     => '2026-12-01',
            'check_out_date'    => '2026-12-03',
            'price_per_night'   => 500000,
            'total_room_amount' => 1000000,
            'status'            => 'occupied',
        ]);

        $confirmedBookingB = Booking::create([
            'booking_code'      => 'BK-SVC-CONFIRMED',
            'user_id'           => $guestB->id,
            'room_id'           => $roomA->id,
            'guest_name'        => 'Guest B Confirmed',
            'guest_phone'       => '0902222222',
            'check_in_date'     => '2026-12-10',
            'check_out_date'    => '2026-12-12',
            'total_room_amount' => 1000000,
            'status'            => 'confirmed',
        ]);

        $activeSvc = Service::create(['name' => 'Water', 'price' => 15000, 'is_available' => true]);
        $stoppedSvc = Service::create(['name' => 'Stopped Spa', 'price' => 300000, 'is_available' => false]);

        $headersA = ['Authorization' => 'Bearer ' . $guestA->createToken('a')->plainTextToken];
        $headersB = ['Authorization' => 'Bearer ' . $guestB->createToken('b')->plainTextToken];
        $headersStaff = ['Authorization' => 'Bearer ' . $receptionist->createToken('s')->plainTextToken];

        // Guest A không thể ghi dịch vụ vào booking của Guest B
        $this->postJson('/api/service-orders', [
            'booking_id' => $bookingB->id,
            'room_id'    => $roomB->id,
            'items'      => [['service_id' => $activeSvc->id, 'quantity' => 1]],
        ], $headersA)->assertForbidden();

        // Không thể gọi dịch vụ khi booking chưa checked_in
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/service-orders', [
            'booking_id' => $confirmedBookingB->id,
            'room_id'    => $roomA->id,
            'items'      => [['service_id' => $activeSvc->id, 'quantity' => 1]],
        ], $headersB)->assertConflict();

        // Không thể gán room_id ngoài booking trên cả /service-orders và /staff/service-orders
        $this->postJson('/api/service-orders', [
            'booking_id' => $bookingB->id,
            'room_id'    => $roomA->id,
            'items'      => [['service_id' => $activeSvc->id, 'quantity' => 1]],
        ], $headersB)->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/staff/service-orders', [
            'booking_id' => $bookingB->id,
            'room_id'    => $roomA->id,
            'items'      => [['service_id' => $activeSvc->id, 'quantity' => 1]],
        ], $headersStaff)->assertUnprocessable();

        // Không thể đặt dịch vụ đã ngừng phục vụ (is_available = false)
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/service-orders', [
            'booking_id'      => $bookingB->id,
            'booking_room_id' => $brB->id,
            'items'           => [['service_id' => $stoppedSvc->id, 'quantity' => 1]],
        ], $headersB)->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/staff/service-orders', [
            'booking_id'      => $bookingB->id,
            'booking_room_id' => $brB->id,
            'items'           => [['service_id' => $stoppedSvc->id, 'quantity' => 1]],
        ], $headersStaff)->assertUnprocessable();

        // Chủ booking đặt hợp lệ cho phòng đang ở -> 201
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/service-orders', [
            'booking_id'      => $bookingB->id,
            'booking_room_id' => $brB->id,
            'items'           => [['service_id' => $activeSvc->id, 'quantity' => 2]],
        ], $headersB)->assertCreated()->assertJsonPath('data.total_amount', '30000.00');
    }

    public function test_active_and_role_middlewares_refresh_user_once_and_propagate_updated_role(): void
    {
        $user = User::factory()->create([
            'role'   => 'guest',
            'status' => 'ACTIVE',
        ]);

        // Bản ghi trong bộ nhớ vẫn là guest, nhưng DB đã cập nhật lên receptionist
        DB::table('users')->where('id', $user->id)->update(['role' => 'receptionist']);
        \Laravel\Sanctum\Sanctum::actingAs($user);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/staff/bookings')->assertOk();
        $userQueries = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn ($q) => str_contains($q, 'from "users"'))
            ->values();
        DB::disableQueryLog();

        // EnsureActiveUser chỉ nạp lại user đúng 1 lần; RequireRole dùng lại user đó
        $this->assertCount(1, $userQueries);

        // Nếu tài khoản bị khóa trực tiếp trong DB, EnsureActiveUser vẫn chặn 403 và thu hồi token
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('role-route-token')->plainTextToken;
        DB::table('users')->where('id', $user->id)->update(['status' => 'BLOCKED']);

        $this->getJson('/api/staff/bookings', ['Authorization' => "Bearer {$token}"])->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
