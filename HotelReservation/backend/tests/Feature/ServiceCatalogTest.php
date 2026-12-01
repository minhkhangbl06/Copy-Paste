<?php

namespace Tests\Feature;

use App\Models\{Booking, Invoice, InvoiceItem, Payment, Room, Service, ServiceOrder, ServiceOrderItem, User};
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role = 'admin', string $status = 'active'): User
    {
        $user = User::factory()->create(compact('role', 'status')); Sanctum::actingAs($user); return $user;
    }
    private function service(array $data = []): Service
    {
        return Service::create($data + ['name' => 'Coffee', 'category' => 'food', 'price' => '120.25', 'unit' => 'ly', 'is_available' => true]);
    }
    private function booking(?User $user = null): Booking
    {
        $room = Room::create(['room_number' => uniqid(), 'room_type' => 'Standard', 'price_per_night' => 500000, 'status' => 'occupied']);
        return Booking::create(['booking_code' => 'BK-' . uniqid(), 'room_id' => $room->id, 'user_id' => $user?->id,
            'guest_name' => 'Isolated test', 'guest_phone' => '0901', 'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(), 'total_room_amount' => 500000, 'deposit_amount' => 0, 'status' => 'checked_in']);
    }
    private function history(Service $service, string $status = 'cancelled'): ServiceOrder
    {
        $booking = $this->booking();
        $order = ServiceOrder::create(['order_code' => 'SO-' . uniqid(), 'booking_id' => $booking->id, 'room_id' => $booking->room_id,
            'status' => $status, 'total_amount' => 240.50, 'charge_to_room' => true, 'is_paid' => false]);
        ServiceOrderItem::create(['service_order_id' => $order->id, 'service_id' => $service->id, 'quantity' => 2,
            'price_at_order' => 120.25, 'unit_price' => 120.25, 'subtotal' => 240.50, 'amount' => 240.50]);
        return $order;
    }
    private function tables(bool $includeServices = true): array
    {
        $tables = ['bookings', 'booking_rooms', 'room_nights', 'rooms', 'service_orders', 'service_order_items', 'invoices', 'invoice_items', 'payments', 'audit_logs'];
        if ($includeServices) $tables[] = 'services';
        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    }
    private function caps(Service $s): array
    {
        return collect($this->getJson('/api/staff/services')->assertOk()->json('data'))->firstWhere('id', $s->id)['capabilities'];
    }
    public function test_auth_active_and_all_roles_on_every_management_operation(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database')); $s = $this->service();
        $calls = [['get', '/api/staff/services'], ['post', '/api/services'], ['patch', '/api/services/' . $s->id], ['delete', '/api/services/' . $s->id]];
        foreach ($calls as [$method, $url]) $this->{$method . 'Json'}($url, [])->assertUnauthorized();
        foreach (['guest', 'receptionist', 'billing', 'housekeeping', 'service_staff', 'admin', 'manager'] as $role) {
            $this->login($role, 'inactive');
            foreach ($calls as [$method, $url]) $this->{$method . 'Json'}($url, [])->assertForbidden();
            $this->login($role);
            if (!in_array($role, ['admin', 'manager'])) {
                foreach ($calls as [$method, $url]) $this->{$method . 'Json'}($url, ['capabilities' => ['can_delete' => true]])->assertForbidden();
            } else {
                $this->getJson('/api/staff/services')->assertOk();
                $id = $this->postJson('/api/services', ['name' => ' New ', 'price' => 0])->assertCreated()->assertJsonPath('data.name', 'New')->json('data.id');
                $this->assertDatabaseHas('services', ['id' => $id, 'unit' => 'lần']);
                $this->patchJson('/api/services/' . $id, ['name' => 'Changed', 'unit' => 'lượt'])->assertOk();
                $this->deleteJson('/api/services/' . $id)->assertOk();
            }
        }
    }
    public function test_shared_validation_search_filters_and_public_contract(): void
    {
        $this->login(); $s = $this->service();
        foreach ([['name' => '   '], ['name' => str_repeat('a', 256)], ['category' => str_repeat('a', 101)],
            ['price' => -1], ['price' => 'NaN'], ['price' => 'INF'], ['price' => '1.001'], ['price' => '10000000000'],
            ['unit' => null], ['unit' => '  '], ['unit' => str_repeat('a', 51)], ['description' => []], ['is_available' => 'yes']] as $bad) {
            $this->postJson('/api/services', $bad + ['name' => 'Valid', 'price' => 0])->assertUnprocessable();
            $this->patchJson('/api/services/' . $s->id, $bad)->assertUnprocessable();
        }
        $this->postJson('/api/services', ['name' => 'Coffee', 'price' => '9999999999.99', 'unit' => ' lần ', 'category' => null])->assertCreated();
        $off = $this->service(['name' => 'Laundry', 'category' => 'laundry', 'is_available' => false]);
        $this->getJson('/api/staff/services?search=Laun&category=laundry&is_available=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $off->id);
        $this->getJson('/api/staff/services?is_available=1')->assertJsonCount(2, 'data');
        $this->getJson('/api/services')->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.capabilities');
        $this->getJson('/api/services?all=1')->assertJsonCount(3, 'data')->assertJsonMissingPath('data.0.capabilities');
        $this->getJson('/api/services/' . $off->id)->assertOk()->assertJsonMissingPath('data.capabilities');
        $zero = $this->service(['name' => '0', 'category' => '0']);
        $this->getJson('/api/staff/services?search=0&category=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $zero->id);
        $this->patchJson('/api/services/999999', ['price' => 10])->assertNotFound(); $this->deleteJson('/api/services/999999')->assertNotFound();
    }
    public static function statuses(): array { return array_map(fn ($s) => [$s], ['pending', 'confirmed', 'in_progress', 'delivered', 'cancelled']); }
    #[DataProvider('statuses')]
    public function test_all_history_locks_identity_delete_and_keeps_old_money(string $status): void
    {
        $this->login(); $s = $this->service(); $order = $this->history($s, $status);
        $invoice = Invoice::create(['invoice_code' => 'INV-' . uniqid(), 'booking_id' => $order->booking_id, 'status' => 'paid',
            'service_charges' => 240.50, 'tax_amount' => 19.24, 'total_amount' => 259.74, 'closed_at' => now()]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'item_type' => 'service', 'description' => 'Old service charge', 'reference_type' => 'service_order', 'reference_id' => $order->id, 'quantity' => 2, 'unit_price' => 120.25, 'amount' => 240.50]);
        Payment::create(['invoice_id' => $invoice->id, 'amount' => 259.74, 'payment_method' => 'cash', 'status' => 'success']);
        Payment::create(['service_order_id' => $order->id, 'amount' => 240.50, 'payment_method' => 'cash', 'status' => 'success']);
        $caps = $this->caps($s); $this->assertFalse($caps['can_change_identity']); $this->assertFalse($caps['can_delete']); $before = $this->tables();
        foreach ([['name' => 'Different'], ['unit' => 'bộ']] as $bad) {
            $this->patchJson('/api/services/' . $s->id, $bad + ['capabilities' => ['can_change_identity' => true]])->assertConflict();
            $this->assertSame($before, $this->tables());
        }
        $this->deleteJson('/api/services/' . $s->id)->assertConflict(); $this->assertSame($before, $this->tables()); $old = $this->tables(false);
        foreach ([false, true] as $available) {
            $this->patchJson('/api/services/' . $s->id, ['name' => $s->name, 'unit' => $s->unit, 'price' => '321.99',
                'category' => 'new group', 'description' => 'Current description', 'is_available' => $available])->assertOk();
            $this->assertSame($old, $this->tables(false));
        }
    }
    public function test_completed_and_cancelled_stays_still_lock_identity_and_old_order_workflow_guards_remain(): void
    {
        $this->login();
        foreach (['checked_out', 'cancelled'] as $status) {
            $s = $this->service(); $order = $this->history($s, 'delivered');
            $order->booking->update(['status' => $status]); $before = $this->tables();
            $this->patchJson('/api/services/' . $s->id, ['unit' => 'new'])->assertConflict();
            $this->deleteJson('/api/services/' . $s->id)->assertConflict(); $this->assertSame($before, $this->tables());
            $this->patchJson('/api/services/' . $s->id, ['is_available' => false, 'price' => 999])->assertOk(); $before = $this->tables();
            $this->postJson('/api/service-orders/' . $order->id . '/pay', ['payment_method' => 'cash'])->assertConflict();
            $this->postJson('/api/service-orders/' . $order->id . '/post-delivery-adjustment', ['reason' => 'Test reason'])->assertConflict();
            $this->assertSame($before, $this->tables());
        }
        $s = $this->service(); $order = $this->history($s, 'pending'); $order->update(['is_paid' => true, 'charge_to_room' => false]);
        $this->patchJson('/api/services/' . $s->id, ['is_available' => false])->assertOk(); $before = $this->tables();
        $this->patchJson('/api/service-orders/' . $order->id . '/status', ['status' => 'cancelled'])->assertUnprocessable();
        $this->postJson('/api/service-orders/' . $order->id . '/pay', ['payment_method' => 'cash'])->assertUnprocessable();
        $this->assertSame($before, $this->tables());
    }
    public function test_unused_active_inactive_delete_only_target_and_never_cascade(): void
    {
        $this->login(); $keep = $this->service(); $this->history($keep);
        foreach ([false, true] as $available) {
            $s = $this->service(['is_available' => $available]); $this->assertTrue($this->caps($s)['can_delete']); $before = $this->tables(false);
            $this->deleteJson('/api/services/' . $s->id)->assertOk(); $this->assertSame($before, $this->tables(false));
            $this->assertSame([$keep->id], Service::pluck('id')->all()); $this->deleteJson('/api/services/' . $s->id)->assertNotFound();
        }
    }
    public function test_stale_capabilities_and_revalidation_after_service_lock(): void
    {
        $this->login();
        foreach (['patch', 'delete'] as $method) {
            $s = $this->service(); $this->assertTrue($this->caps($s)['can_delete']); $this->history($s);
            $this->{$method . 'Json'}('/api/services/' . $s->id, ['name' => 'Stale', 'capabilities' => ['can_change_identity' => true, 'can_delete' => true]])->assertConflict();
            $s = $this->service(); $this->assertTrue($this->caps($s)['can_delete']); $inserted = (object) ['changed' => false];
            DB::listen(function ($q) use ($s, $inserted) {
                if (!$inserted->changed && str_starts_with($q->sql, 'select * from "services" where "services"."id"')
                    && ($q->bindings[0] ?? null) === $s->id && DB::transactionLevel() > 1) { $inserted->changed = true; $this->history($s); }
            });
            $this->{$method . 'Json'}('/api/services/' . $s->id, ['name' => 'Stale'])->assertConflict();
            $this->assertTrue($inserted->changed); $this->assertDatabaseHas('services', ['id' => $s->id, 'name' => 'Coffee']);
        }
    }
    public function test_guest_staff_new_orders_server_price_and_both_sequential_stale_orderings(): void
    {
        foreach (['guest', 'receptionist'] as $role) {
            $user = $this->login($role); $booking = $this->booking($user); $a = $this->service(); $b = $this->service();
            $endpoint = $role === 'guest' ? '/api/service-orders' : '/api/staff/service-orders';
            $payload = ['booking_id' => $booking->id, 'room_id' => $booking->room_id, 'items' => [
                ['service_id' => $a->id, 'quantity' => 2, 'price' => 1], ['service_id' => $b->id, 'quantity' => 1, 'unit_price' => 1]]];
            $this->login(); $this->patchJson('/api/services/' . $a->id, ['price' => '200.25'])->assertOk(); Sanctum::actingAs($user);
            $order = $this->postJson($endpoint, $payload)->assertCreated()->assertJsonPath('data.total_amount', '520.75')->json('data');
            $this->login(); $this->patchJson('/api/services/' . $b->id, ['is_available' => false])->assertOk();
            $before = $this->tables(); Sanctum::actingAs($user); $this->postJson($endpoint, $payload)->assertUnprocessable(); $this->assertSame($before, $this->tables());
            $this->login('service_staff'); $this->getJson('/api/service-orders')->assertOk();
            $this->patchJson('/api/service-orders/' . $order['id'] . '/status', ['status' => 'delivered'])->assertOk();
            $this->login(); $this->deleteJson('/api/services/' . $a->id)->assertConflict();
            $deleted = $this->service(); $this->deleteJson('/api/services/' . $deleted->id)->assertOk(); $payload['items'][1]['service_id'] = $deleted->id;
            $before = $this->tables(); Sanctum::actingAs($user);
            $this->postJson($endpoint, $payload)->assertUnprocessable()->assertJsonPath('message', 'Dịch vụ không còn phục vụ. Vui lòng chọn lại.');
            $this->assertSame($before, $this->tables());
        }
    }
    public function test_lock_intent_before_history_reads_for_patch_delete_and_creation(): void
    {
        $this->login(); $s = $this->service(); $booking = $this->booking(); $connection = DB::connection(); $grammar = $connection->getQueryGrammar(); $events = [];
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value) { return $value === true ? '/* catalog-for-update */' : ''; }
        });
        DB::listen(function ($q) use (&$events) { $events[] = [$q->sql, DB::transactionLevel()]; });
        try {
            foreach (['patch', 'delete', 'create'] as $operation) {
                $events = [];
                if ($operation === 'patch') $this->patchJson('/api/services/' . $s->id, ['name' => 'New name'])->assertOk();
                elseif ($operation === 'delete') $this->deleteJson('/api/services/' . $s->id)->assertOk();
                else { $s = $this->service(); $this->postJson('/api/staff/service-orders', ['booking_id' => $booking->id, 'room_id' => $booking->room_id, 'items' => [['service_id' => $s->id, 'quantity' => 1]]])->assertCreated(); }
                $lock = collect($events)->search(fn ($e) => str_contains($e[0], 'from "services"') && str_contains($e[0], 'catalog-for-update'));
                $related = collect($events)->search(fn ($e) => str_contains($e[0], 'service_order_items'));
                $this->assertNotFalse($lock); $this->assertNotFalse($related); $this->assertLessThan($related, $lock); $this->assertGreaterThan(1, $events[$lock][1]);
            }
        } finally { $connection->setQueryGrammar($grammar); }
    }
    public function test_deleted_or_deactivated_before_service_lock_rolls_back_multi_item(): void
    {
        $this->login(); $booking = $this->booking();
        foreach (['deleted', 'inactive'] as $scenario) {
            $a = $this->service(); $b = $this->service(); $changed = (object) ['changed' => false]; $orders = ServiceOrder::count(); $items = ServiceOrderItem::count();
            DB::listen(function ($q) use ($b, $scenario, $changed) {
                if (!$changed->changed && str_starts_with($q->sql, 'select * from "bookings" where "bookings"."id"') && DB::transactionLevel() > 1) {
                    $changed->changed = true; if ($scenario === 'deleted') $b->delete(); else $b->update(['is_available' => false]);
                }
            });
            $this->postJson('/api/staff/service-orders', ['booking_id' => $booking->id, 'room_id' => $booking->room_id,
                'items' => [['service_id' => $a->id, 'quantity' => 1], ['service_id' => $b->id, 'quantity' => 1]]])->assertUnprocessable();
            $this->assertTrue($changed->changed); $this->assertSame($orders, ServiceOrder::count()); $this->assertSame($items, ServiceOrderItem::count());
        }
    }
    public function test_fk_conflict_friendly_unrelated_database_errors_propagate(): void
    {
        $this->login(); $s = $this->service(); $before = $this->tables(); $connection = DB::connection(); $mode = 'fk';
        $connection->beforeExecuting(function ($sql) use ($connection, &$mode) {
            if (str_starts_with($sql, 'delete from "services"')) {
                $e = new \PDOException($mode === 'fk' ? 'Foreign key violation' : 'Unrelated unique failure');
                $e->errorInfo = ['23000', $mode === 'fk' ? 1451 : 1062, 'test-only']; throw new QueryException($connection->getName(), $sql, [], $e);
            }
        });
        $this->deleteJson('/api/services/' . $s->id)->assertConflict(); $this->assertSame($before, $this->tables());
        $mode = 'other'; $this->withoutExceptionHandling();
        try { $this->deleteJson('/api/services/' . $s->id); $this->fail('Unrelated error must propagate.'); }
        catch (QueryException $e) { $this->assertSame(1062, $e->errorInfo[1]); }
        $this->assertSame($before, $this->tables());
    }
}
