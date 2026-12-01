<?php

namespace Tests\Feature;

use App\Models\{Booking, BookingRoom, HousekeepingEvent, HousekeepingTask, Invoice, InvoiceItem, Payment, Room, RoomNight, RoomType, RoomTypeImage, ServiceOrder, User};
use App\Services\{BookingCreationService, InvoiceCalculationService, RoomManagementRules};
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RoomManagementTest extends TestCase
{
    use RefreshDatabase;

    private RoomType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
        $this->type = RoomType::create(['name' => 'Standard', 'base_price' => 500000, 'max_guests' => 2]);
    }

    private function login(string $role = 'admin', string $status = 'active'): void
    {
        Sanctum::actingAs(User::factory()->create(compact('role', 'status')));
    }

    private function room(array $overrides = []): Room
    {
        return Room::create($overrides + ['room_number' => 'R-' . uniqid(), 'room_type_id' => $this->type->id,
            'room_type' => $this->type->name, 'price_per_night' => 500000, 'floor' => 1, 'status' => 'available', 'is_active' => true]);
    }

    private function booking(?Room $room = null, array $overrides = []): Booking
    {
        return Booking::create($overrides + ['booking_code' => 'BK-' . uniqid(), 'room_id' => $room?->id,
            'guest_name' => 'Test guest', 'guest_phone' => '0901234567', 'check_in_date' => '2026-11-30',
            'check_out_date' => '2026-12-02', 'total_room_amount' => 1000000, 'deposit_amount' => 500000, 'status' => 'cancelled']);
    }

    private function link(Booking $booking, Room $room, array $overrides = []): BookingRoom
    {
        return BookingRoom::create($overrides + ['booking_id' => $booking->id, 'room_id' => $room->id,
            'check_in_date' => $booking->check_in_date, 'check_out_date' => $booking->check_out_date,
            'price_per_night' => 500000, 'total_room_amount' => 1000000, 'status' => 'reserved']);
    }

    private function caps(Room $room): array
    {
        $rows = $this->getJson('/api/staff/rooms')->assertOk()->json('data');
        return collect($rows)->firstWhere('id', $room->id)['capabilities'];
    }

    public function test_auth_active_roles_and_delete(): void
    {
        $room = $this->room();
        foreach (['get', 'post', 'patch', 'delete'] as $method) {
            $this->{$method . 'Json'}('/api/staff/rooms' . (in_array($method, ['patch', 'delete']) ? '/' . $room->id : ''), [])->assertUnauthorized();
        }
        foreach (['guest', 'receptionist', 'billing', 'housekeeping', 'service_staff'] as $role) {
            $this->login($role);
            $this->getJson('/api/staff/rooms')->assertForbidden();
            $this->postJson('/api/staff/rooms', [])->assertForbidden();
            $this->patchJson('/api/staff/rooms/' . $room->id, [])->assertForbidden();
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertForbidden();
            $this->login($role, 'inactive');
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertForbidden();
        }
        foreach (['admin', 'manager'] as $role) {
            $this->login($role, 'inactive');
            $this->getJson('/api/staff/rooms')->assertForbidden();
            $this->postJson('/api/staff/rooms', [])->assertForbidden();
            $this->patchJson('/api/staff/rooms/' . $room->id, [])->assertForbidden();
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertForbidden();
            $this->login($role);
            $this->getJson('/api/staff/rooms')->assertOk();
            $new = $this->postJson('/api/staff/rooms', ['room_number' => ' ' . $role . ' ', 'room_type_id' => $this->type->id, 'floor' => 0, 'price_per_night' => '123.45'])
                ->assertCreated()->assertJsonPath('data.room_number', $role)->assertJsonPath('data.status', 'available')->assertJsonPath('data.is_active', true)->json('data');
            $this->patchJson('/api/staff/rooms/' . $new['id'], ['floor' => 2])->assertOk();
            $this->deleteJson('/api/staff/rooms/' . $new['id'])->assertOk();
        }
    }

    public function test_validation_unique_inactive_and_server_type_and_images(): void
    {
        $this->login();
        $inactive = $this->room(['room_number' => 'OFF', 'is_active' => false]);
        $valid = ['room_number' => 'NEW', 'room_type_id' => $this->type->id, 'floor' => 0, 'price_per_night' => '0'];
        foreach ([['room_number' => ' OFF '], ['room_number' => '   '], ['room_number' => str_repeat('x', 256)],
            ['room_type_id' => 9999], ['room_type_id' => null], ['floor' => -1], ['floor' => 1.5],
            ['price_per_night' => -1], ['price_per_night' => '1.001'], ['price_per_night' => '10000000000'],
            ['status' => 'occupied'], ['room_type' => 'injected'], ['is_active' => false], ['images' => []]] as $bad) {
            $this->postJson('/api/staff/rooms', array_replace($valid, $bad))->assertUnprocessable();
        }
        RoomTypeImage::create(['room_type_id' => $this->type->id, 'path' => 'test-only.png', 'is_primary' => true]);
        $new = $this->postJson('/api/staff/rooms', $valid)->assertCreated()->assertJsonPath('data.price_per_night', '0.00')
            ->assertJsonPath('data.room_type', 'Standard')->assertJsonCount(1, 'data.room_type_detail.images')->json('data.id');
        foreach ([['status' => 'dirty'], ['room_type' => 'Injected'], ['floor' => null], ['room_type_id' => 9999], ['room_number' => 'OFF']] as $bad) {
            $this->patchJson('/api/staff/rooms/' . $new, $bad)->assertUnprocessable();
        }
        $other = RoomType::create(['name' => 'Suite', 'base_price' => 900000, 'max_guests' => 4]);
        $this->patchJson('/api/staff/rooms/' . $new, ['room_type_id' => $other->id])->assertOk()->assertJsonPath('data.room_type', 'Suite')->assertJsonPath('data.price_per_night', '0.00');
        $this->getJson('/api/staff/rooms?is_active=0&search=OFF&room_type_id=' . $this->type->id)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inactive->id);
        // Database uniqueness is the final arbiter even when application validation races.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->room(['room_number' => 'OFF']);
    }

    public static function historySources(): array
    {
        return array_map(fn ($v) => [$v], ['legacy', 'allocation_cancelled', 'allocation_checked_out', 'night_direct', 'night_link', 'service_direct', 'service_link', 'service_legacy', 'invoice_direct', 'invoice_link', 'task', 'event']);
    }

    #[DataProvider('historySources')]
    public function test_every_history_source_locks_identity_and_returns_reason(string $source): void
    {
        $this->login(); $room = $this->room(); $other = $this->room();
        $booking = $this->booking(in_array($source, ['legacy', 'service_legacy']) ? $room : null);
        $link = null;
        if (in_array($source, ['allocation_cancelled', 'allocation_checked_out', 'night_link', 'service_link', 'invoice_link'])) {
            $link = $this->link($booking, $room, ['status' => $source === 'allocation_checked_out' ? 'checked_out' : 'cancelled']);
        }
        if (str_starts_with($source, 'night')) {
            $link ??= $this->link($booking, $other);
            RoomNight::create(['booking_room_id' => $link->id, 'room_id' => $source === 'night_direct' ? $room->id : $other->id, 'stay_date' => '2026-11-30', 'rate_applied' => 500000, 'status' => 'released']);
        }
        if (str_starts_with($source, 'service')) ServiceOrder::create(['order_code' => 'SO-test', 'booking_id' => $booking->id, 'room_id' => $source === 'service_direct' ? $room->id : null, 'booking_room_id' => $link?->id, 'status' => 'cancelled']);
        if (str_starts_with($source, 'invoice')) {
            $invoice = Invoice::create(['invoice_code' => 'INV-test', 'booking_id' => $booking->id]);
            InvoiceItem::create(['invoice_id' => $invoice->id, 'room_id' => $source === 'invoice_direct' ? $room->id : null, 'booking_room_id' => $link?->id, 'item_type' => 'room_night', 'description' => 'Original']);
        }
        if (in_array($source, ['task', 'event'])) {
            $task = HousekeepingTask::create(['room_id' => $room->id, 'status' => 'done']);
            if ($source === 'event') HousekeepingEvent::create(['task_id' => $task->id, 'event_type' => 'completed']);
        }
        $caps = $this->caps($room);
        $this->assertFalse($caps['can_change_identity']);
        $this->assertFalse($caps['can_delete']);
        $beforeDelete = $this->allTables();
        $this->assertUserMessage($this->deleteJson('/api/staff/rooms/' . $room->id)->assertConflict()->json('message'));
        $this->assertSame($beforeDelete, $this->allTables());
        $needle = match (true) {
            str_starts_with($source, 'night') => 'lưu trú theo đêm', str_starts_with($source, 'service') => 'đơn dịch vụ',
            str_starts_with($source, 'invoice') => 'chi tiết hóa đơn', $source === 'task' => 'công việc buồng phòng',
            $source === 'event' => 'nhật ký buồng phòng', $source === 'legacy' => 'đơn đặt phòng', default => 'phân cho đơn đặt phòng',
        };
        $this->assertStringContainsString($needle, implode(' ', $caps['reasons']['identity']));
        $type = RoomType::create(['name' => 'New type', 'base_price' => 1, 'max_guests' => 2]);
        foreach ([['room_number' => 'Changed'], ['room_type_id' => $type->id]] as $patch) {
            $message = $this->patchJson('/api/staff/rooms/' . $room->id, $patch)->assertConflict()->json('message');
            $this->assertStringContainsString($room->room_number, $message); $this->assertStringContainsString($needle, $message);
            $this->assertStringContainsString('Đổi số phòng/hạng', $message); $this->assertUserMessage($message);
        }
        $this->patchJson('/api/staff/rooms/' . $room->id, ['floor' => 3, 'is_active' => false])->assertOk();
    }

    public static function unresolvedBookings(): array
    {
        $cases = [];
        foreach (['legacy', 'multiroom', 'night'] as $source) foreach (['pending', 'confirmed', 'checked_in'] as $status) foreach (['past', 'future'] as $when) $cases[] = [$source, $status, $when];
        return $cases;
    }

    #[DataProvider('unresolvedBookings')]
    public function test_unresolved_bookings_always_block_floor_and_deactivate(string $source, string $status, string $when): void
    {
        $this->login(); $room = $this->room();
        $booking = $this->booking($source === 'legacy' ? $room : null, ['status' => $status,
            'check_in_date' => $when === 'past' ? '2026-01-01' : '2027-01-01', 'check_out_date' => $when === 'past' ? '2026-01-03' : '2027-01-03']);
        if ($source !== 'legacy') {
            $link = $this->link($booking, $source === 'night' ? $this->room() : $room, ['status' => 'cancelled']);
            if ($source === 'night') RoomNight::create(['booking_room_id' => $link->id, 'room_id' => $room->id, 'stay_date' => '2027-01-01']);
        }
        foreach (['Sửa tầng' => ['floor' => 9], 'Ngừng hoạt động' => ['is_active' => false]] as $action => $patch) {
            $message = $this->patchJson('/api/staff/rooms/' . $room->id, $patch)->assertConflict()->json('message');
            $this->assertStringContainsString($action, $message); $this->assertUserMessage($message);
        }
        $caps = $this->caps($room); $this->assertFalse($caps['can_change_floor']); $this->assertFalse($caps['can_deactivate']);
        $this->assertStringContainsString($booking->booking_code, implode(' ', $caps['reasons']['floor']));
        $this->assertStringContainsString('chưa hoàn tất', implode(' ', $caps['reasons']['deactivate']));
        $this->assertUserMessage(implode(' ', $caps['reasons']['deactivate']));
        $this->assertTrue($room->fresh()->is_active); $this->assertSame(1, $room->fresh()->floor);
    }

    public function test_occupied_and_open_housekeeping_locks_and_reactivation_retains_status(): void
    {
        $this->login(); $room = $this->room(['status' => 'occupied']);
        $this->patchJson('/api/staff/rooms/' . $room->id, ['floor' => 2])->assertConflict();
        $this->patchJson('/api/staff/rooms/' . $room->id, ['is_active' => false])->assertConflict();
        $room->update(['status' => 'dirty']);
        foreach (['pending', 'in_progress'] as $status) {
            $task = HousekeepingTask::create(['room_id' => $room->id, 'status' => $status]);
            $this->patchJson('/api/staff/rooms/' . $room->id, ['is_active' => false])->assertConflict();
            $this->assertSame([], $this->caps($room)['reasons']['floor']);
            $this->patchJson('/api/staff/rooms/' . $room->id, ['floor' => 2])->assertOk();
            $task->update(['status' => 'cancelled']);
        }
        foreach (['dirty', 'maintenance'] as $status) {
            $room->update(['status' => $status]);
            $this->patchJson('/api/staff/rooms/' . $room->id, ['is_active' => false])->assertOk()->assertJsonPath('data.status', $status);
            $this->patchJson('/api/staff/rooms/' . $room->id, ['is_active' => true])->assertOk()->assertJsonPath('data.status', $status);
        }
    }

    private function snapshotTables(): array
    {
        return collect(['bookings', 'booking_rooms', 'room_nights', 'invoices', 'invoice_items', 'payments'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    }

    public static function snapshotCases(): array
    {
        return [['confirmed'], ['pending'], ['checked_in']];
    }

    #[DataProvider('snapshotCases')]
    public function test_safe_price_edit_and_sync_preserve_calculations_and_all_snapshots(string $status): void
    {
        $this->login(); $room = $this->room(); $other = $this->room();
        $start = $status === 'pending' ? '2026-12-07' : '2026-11-30';
        $end = $status === 'pending' ? '2026-12-09' : '2026-12-02';
        $booking = app(BookingCreationService::class)->create([$room->id, $other->id], Carbon::parse($start), Carbon::parse($end), ['guest_name' => 'Snapshot guest', 'guest_phone' => '0901', 'set_legacy_room_id' => true]);
        $booking->update(['status' => $status, 'deposit_received_at' => now(), 'deposit_paid_amount' => $booking->deposit_amount]);
        if ($status === 'checked_in') $room->update(['status' => 'occupied']);
        $invoice = Invoice::create(['invoice_code' => 'INV-snapshot', 'booking_id' => $booking->id, 'room_charges' => 2000000, 'total_amount' => 1080000, 'deposit_deducted' => 1000000, 'status' => 'partially_paid']);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'room_id' => $room->id, 'item_type' => 'room_night', 'description' => 'Snapshot', 'unit_price' => 500000, 'amount' => 500000]);
        Payment::create(['invoice_id' => $invoice->id, 'transaction_code' => 'PAY-test', 'amount' => 12345, 'payment_method' => 'cash', 'status' => 'success']);
        $before = $this->snapshotTables();
        $calculate = fn () => app(InvoiceCalculationService::class)->calculateBookingCharges($booking->fresh(['room', 'bookingRooms.roomNights', 'bookingRooms.room']), Carbon::parse($end . ' 19:00:00'));
        $calc = $calculate();
        $this->patchJson('/api/staff/rooms/' . $room->id, ['price_per_night' => 700000])->assertOk();
        $this->assertSame($before, $this->snapshotTables()); $this->assertEquals($calc, $calculate());
        $this->patchJson('/api/room-types/' . $this->type->id, ['base_price' => 900000, 'sync_room_prices' => true])->assertOk();
        $this->assertSame('900000.00', $room->fresh()->price_per_night); $this->assertSame('900000.00', $other->fresh()->price_per_night);
        $this->assertSame($before, $this->snapshotTables()); $this->assertEquals($calc, $calculate());
        $new = app(BookingCreationService::class)->create([$room->id], Carbon::parse('2026-12-14'), Carbon::parse('2026-12-15'), ['guest_name' => 'New guest', 'guest_phone' => '0901']);
        $this->assertSame('900000.00', $new->bookingRooms->first()->price_per_night);
    }

    public function test_legacy_price_guard_blocks_edit_and_entire_sync_even_with_closed_invoice(): void
    {
        $this->login(); $safe = $this->room(); $unsafe = $this->room();
        $booking = $this->booking($unsafe, ['status' => 'checked_out']);
        Invoice::create(['booking_id' => $booking->id, 'invoice_code' => 'INV-closed', 'status' => 'paid', 'closed_at' => now()]);
        $before = $this->snapshotTables();
        $this->assertFalse($this->caps($unsafe)['can_change_price']);
        $this->patchJson('/api/staff/rooms/' . $unsafe->id, ['price_per_night' => 600000])->assertConflict()->assertSee($booking->booking_code);
        $this->patchJson('/api/room-types/' . $this->type->id, ['name' => 'Must rollback', 'base_price' => 900000, 'sync_room_prices' => true])->assertConflict()->assertSee($unsafe->room_number);
        $this->assertUserMessage($this->patchJson('/api/staff/rooms/' . $unsafe->id, ['price_per_night' => 600000])->assertConflict()->json('message'));
        $this->assertUserMessage($this->patchJson('/api/room-types/' . $this->type->id, ['base_price' => 900000, 'sync_room_prices' => true])->assertConflict()->json('message'));
        $this->assertSame('Standard', $this->type->fresh()->name); $this->assertSame('500000.00', $this->type->fresh()->base_price);
        $this->assertSame('500000.00', $safe->fresh()->price_per_night); $this->assertSame('500000.00', $unsafe->fresh()->price_per_night);
        $this->assertSame($before, $this->snapshotTables());
    }

    public function test_zero_or_cancelled_snapshot_with_legacy_fallback_is_not_assumed_safe(): void
    {
        $this->login();
        foreach (['zero', 'cancelled'] as $case) {
            $room = $this->room(); $booking = $this->booking($room);
            $this->link($booking, $room, $case === 'zero' ? ['price_per_night' => 0, 'total_room_amount' => 0] : ['status' => 'cancelled']);
            $this->patchJson('/api/staff/rooms/' . $room->id, ['price_per_night' => 600000])->assertConflict();
        }
    }

    public function test_base_snapshot_without_room_nights_is_safe_and_zero_multiroom_without_legacy_is_safe(): void
    {
        $this->login();
        foreach ([false, true] as $zero) {
            $room = $this->room(); $booking = $this->booking($zero ? null : $room);
            $this->link($booking, $room, ['price_per_night' => $zero ? 0 : 500000, 'total_room_amount' => $zero ? 0 : 1000000]);
            $calc = fn () => app(InvoiceCalculationService::class)->calculateBookingCharges($booking->fresh(['room', 'bookingRooms.room', 'bookingRooms.roomNights']), Carbon::parse('2026-12-02 19:00:00'));
            $before = $calc();
            $this->patchJson('/api/staff/rooms/' . $room->id, ['price_per_night' => 700000])->assertOk();
            $this->assertEquals($before, $calc());
        }
    }

    public function test_patch_revalidates_history_after_room_lock_even_when_list_was_unlocked(): void
    {
        $this->login(); $room = $this->room();
        $this->assertTrue($this->caps($room)['can_change_identity']);
        $inserted = false;
        DB::listen(function ($query) use ($room, &$inserted) {
            if (!$inserted && str_starts_with($query->sql, 'select * from "rooms" where "rooms"."id"') && DB::transactionLevel() > 1) {
                $inserted = true; $this->booking($room);
            }
        });
        $this->patchJson('/api/staff/rooms/' . $room->id, ['room_number' => 'Race-renamed'])->assertConflict();
        $this->assertTrue($inserted); $this->assertSame($room->room_number, $room->fresh()->room_number);
    }

    public function test_inactive_inventory_history_readable_but_create_and_checkin_denied(): void
    {
        $this->login(); $room = $this->room(['is_active' => false]);
        $this->getJson('/api/rooms')->assertJsonCount(1, 'data');
        $this->getJson('/api/rooms/' . $room->id)->assertOk();
        $this->getJson('/api/rooms/available?check_in_date=2026-11-30&check_out_date=2026-12-02')->assertJsonCount(0, 'data.rooms');
        $payload = ['room_ids' => [$room->id], 'guest_name' => 'Inactive test', 'guest_phone' => '0901', 'check_in_date' => '2026-11-30', 'check_out_date' => '2026-12-02'];
        foreach (['/api/bookings', '/api/staff/bookings'] as $endpoint) $this->postJson($endpoint, $payload)->assertConflict();
        $booking = $this->booking($room, ['status' => 'confirmed', 'deposit_amount' => 0]);
        $this->postJson('/api/staff/bookings/' . $booking->id . '/check-in')->assertConflict();
        $this->getJson('/api/staff/bookings/' . $booking->id)->assertOk()->assertJsonPath('data.room.id', $room->id);
    }

    public function test_shared_room_lock_is_requested_before_revalidation_and_all_sync_writes(): void
    {
        $this->login(); $a = $this->room(); $b = $this->room();
        $connection = DB::connection(); $grammar = $connection->getQueryGrammar(); $events = [];
        // SQLite does not lock rows; record the actual builder lock intent without claiming production concurrency.
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value) { return $value === true ? '/* room-test-for-update */' : ''; }
        });
        DB::listen(function ($query) use (&$events) { $events[] = [$query->sql, DB::transactionLevel()]; });
        try {
            $this->patchJson('/api/staff/rooms/' . $a->id, ['floor' => 2])->assertOk();
            $lock = collect($events)->search( fn ($e) => str_contains($e[0], 'from "rooms"') && str_contains($e[0], 'room-test-for-update'));
            $history = collect($events)->search( fn ($e) => str_contains($e[0], 'from "bookings"'));
            $this->assertNotFalse($lock); $this->assertLessThan($history, $lock); $this->assertGreaterThan(1, $events[$lock][1]);
            $events = [];
            $this->patchJson('/api/room-types/' . $this->type->id, ['base_price' => 700000, 'sync_room_prices' => true])->assertOk();
            $locks = array_values(array_filter($events, fn ($e) => str_contains($e[0], 'room-test-for-update')));
            $this->assertStringContainsString('from "room_types"', $locks[0][0]);
            $this->assertStringContainsString('from "rooms"', $locks[1][0]); $this->assertStringContainsString('order by "id" asc', $locks[1][0]);
            $firstWrite = collect($events)->search(fn ($e) => str_starts_with($e[0], 'update '));
            $bookingChecks = array_filter(array_slice($events, 0, $firstWrite), fn ($e) => str_starts_with($e[0], 'select * from "bookings"'));
            $this->assertCount(2, $bookingChecks, 'Every room is checked before the first type or room write.');
            $events = [];
            app(BookingCreationService::class)->create([$b->id, $a->id], Carbon::parse('2026-12-07'), Carbon::parse('2026-12-08'), ['guest_name' => 'Lock test', 'guest_phone' => '0901']);
            $locks = array_values(array_filter($events, fn ($e) => str_contains($e[0], 'room-test-for-update')));
            $this->assertStringContainsString('from "rooms"', $locks[0][0]); $this->assertStringContainsString('order by "id" asc', $locks[0][0]);
        } finally { $connection->setQueryGrammar($grammar); }
    }
    private function assertUserMessage(string $message): void
    {
        $this->assertDoesNotMatchRegularExpression('/legacy|snapshot|calculator|room_id|booking_rooms|room_nights|service_orders|invoice_items|housekeeping_|checked_in|pending|confirmed|occupied/i', $message);
    }

    private function allTables(): array
    {
        return collect(['rooms', 'room_types', 'room_type_images', 'room_rates', 'bookings', 'booking_rooms', 'room_nights',
            'service_orders', 'service_order_items', 'invoices', 'invoice_items', 'payments', 'housekeeping_tasks', 'housekeeping_events'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    }

    public function test_delete_unused_active_and_inactive_only_one_room_and_missing_returns_404(): void
    {
        $this->login(); $keep = $this->room();
        RoomTypeImage::create(['room_type_id' => $this->type->id, 'path' => 'shared.png', 'is_primary' => true]);
        foreach ([true, false] as $active) {
            $room = $this->room(['is_active' => $active]);
            $before = $this->allTables(); unset($before['rooms']);
            $this->assertTrue($this->caps($room)['can_delete']);
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertOk();
            $this->assertDatabaseMissing('rooms', ['id' => $room->id]);
            $after = $this->allTables(); unset($after['rooms']);
            $this->assertSame($before, $after); $this->assertSame([$keep->id], Room::pluck('id')->all());
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertNotFound()->assertJsonPath('message', 'Không tìm thấy phòng.');
        }
        $occupied = $this->room(['status' => 'occupied']); $before = $this->allTables();
        $this->assertFalse($this->caps($occupied)['can_delete']);
        $this->deleteJson('/api/staff/rooms/' . $occupied->id)->assertConflict()->assertJsonPath('message', 'Phòng ' . $occupied->room_number . ' — Xóa: Phòng đang có khách.');
        $this->assertSame($before, $this->allTables());
    }

    public function test_invoice_payments_and_service_items_through_booking_are_preserved(): void
    {
        $this->login();
        foreach (['legacy', 'allocation'] as $source) {
            $room = $this->room(); $booking = $this->booking($source === 'legacy' ? $room : null);
            if ($source === 'allocation') $this->link($booking, $room, ['status' => 'cancelled']);
            $invoice = Invoice::create(['invoice_code' => 'INV-' . $source, 'booking_id' => $booking->id, 'status' => 'paid']);
            Payment::create(['invoice_id' => $invoice->id, 'amount' => 100, 'payment_method' => 'cash', 'status' => 'success']);
            $order = ServiceOrder::create(['order_code' => 'SO-' . $source, 'booking_id' => $booking->id, 'status' => 'cancelled']);
            $service = \App\Models\Service::create(['name' => 'Test service', 'price' => 100, 'category' => 'other', 'is_available' => true]);
            \App\Models\ServiceOrderItem::create(['service_order_id' => $order->id, 'service_id' => $service->id, 'quantity' => 1, 'price_at_order' => 100, 'subtotal' => 100]);
            Payment::create(['service_order_id' => $order->id, 'amount' => 100, 'payment_method' => 'cash', 'status' => 'success']);
            $before = $this->allTables();
            $message = $this->deleteJson('/api/staff/rooms/' . $room->id)->assertConflict()->json('message');
            $this->assertUserMessage($message); $this->assertStringContainsString('Xóa', $message);
            $this->assertSame($before, $this->allTables());
            $this->patchJson('/api/staff/rooms/' . $room->id, ['is_active' => false])->assertOk();
        }
    }

    public function test_delete_revalidates_booking_and_task_after_lock_despite_stale_list(): void
    {
        $this->login();
        foreach (['booking', 'task'] as $source) {
            $room = $this->room(); $this->assertTrue($this->caps($room)['can_delete']); $inserted = false;
            DB::listen(function ($query) use ($room, $source, &$inserted) {
                if (!$inserted && str_starts_with($query->sql, 'select * from "rooms" where "rooms"."id"')
                    && ($query->bindings[0] ?? null) === $room->id && DB::transactionLevel() > 1) {
                    $inserted = true;
                    if ($source === 'booking') $this->booking($room);
                    else HousekeepingTask::create(['room_id' => $room->id, 'status' => 'done']);
                }
            });
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertConflict();
            $this->assertTrue($inserted); $this->assertDatabaseHas('rooms', ['id' => $room->id]);
        }
    }

    public function test_booking_then_delete_and_delete_then_multiroom_booking_simulated_ordering(): void
    {
        $this->login(); $a = $this->room(); $b = $this->room();
        $create = fn ($ids) => app(BookingCreationService::class)->create($ids, Carbon::parse('2026-12-07'), Carbon::parse('2026-12-08'), ['guest_name' => 'Race test', 'guest_phone' => '0901']);
        $create([$a->id, $b->id]); $before = $this->allTables();
        $this->deleteJson('/api/staff/rooms/' . $a->id)->assertConflict();
        $this->assertSame($before, $this->allTables());
        $c = $this->room(); $d = $this->room();
        $this->deleteJson('/api/staff/rooms/' . $d->id)->assertOk(); $before = $this->allTables();
        try { $create([$c->id, $d->id]); $this->fail('Missing room must reject the whole booking.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertSame($before, $this->allTables());
    }

    public function test_delete_requests_type_then_room_lock_before_history_reads_and_handles_fk_conflict(): void
    {
        $this->login(); $room = $this->room(); $connection = DB::connection(); $grammar = $connection->getQueryGrammar(); $events = [];
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value) { return $value === true ? '/* delete-for-update */' : ''; }
        });
        DB::listen(function ($query) use (&$events) { $events[] = [$query->sql, DB::transactionLevel()]; });
        try {
            $this->deleteJson('/api/staff/rooms/' . $room->id)->assertOk();
            $locks = array_values(array_filter($events, fn ($e) => str_contains($e[0], 'delete-for-update')));
            $this->assertCount(2, $locks);
            $this->assertStringContainsString('from "room_types"', $locks[0][0]);
            $this->assertStringContainsString('from "rooms"', $locks[1][0]);
            $lock = collect($events)->search(fn ($e) => str_contains($e[0], 'from "rooms"') && str_contains($e[0], 'delete-for-update'));
            $history = collect($events)->search(fn ($e) => str_contains($e[0], 'from "bookings"'));
            $this->assertLessThan($history, $lock); $this->assertGreaterThan(1, $events[$lock][1]);
        } finally { $connection->setQueryGrammar($grammar); }
        $room = $this->room(); $before = $this->allTables(); $thrown = false;
        $connection->beforeExecuting(function ($sql) use (&$thrown, $connection) {
            if (!$thrown && str_starts_with($sql, 'delete from "rooms"')) {
                $thrown = true;
                throw new \Illuminate\Database\QueryException($connection->getName(), $sql, [], new \PDOException('Foreign key conflict', 23000));
            }
        });
        $message = $this->deleteJson('/api/staff/rooms/' . $room->id)->assertConflict()->json('message');
        $this->assertTrue($thrown); $this->assertUserMessage($message); $this->assertSame($before, $this->allTables());
    }

}
