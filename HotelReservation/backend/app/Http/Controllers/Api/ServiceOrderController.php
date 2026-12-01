<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderItem;
use App\Services\InvoiceCalculationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ServiceOrderController extends Controller
{
    private const ALLOWED_TRANSITIONS = [
        'pending'     => ['confirmed', 'in_progress', 'delivered', 'cancelled'],
        'confirmed'   => ['in_progress', 'delivered', 'cancelled'],
        'in_progress' => ['delivered', 'cancelled'],
        'delivered'   => [],
        'cancelled'   => [],
    ];

    /**
     * Lấy danh sách đơn dịch vụ (Có thể lọc theo booking_id, booking_room_id, room_id, status).
     */
    public function index(Request $request): JsonResponse
    {
        $query = ServiceOrder::with([
            'items.service',
            'booking.room',
            'bookingRoom.room',
            'room',
            'payments',
        ]);

        if ($request->filled('booking_id')) {
            $query->where('booking_id', $request->query('booking_id'));
        }

        if ($request->filled('booking_room_id')) {
            $query->where('booking_room_id', $request->query('booking_room_id'));
        }

        if ($request->filled('room_id')) {
            $query->where(function ($q) use ($request) {
                $q->where('room_id', $request->query('room_id'))
                  ->orWhereHas('bookingRoom', function ($bq) use ($request) {
                      $bq->where('room_id', $request->query('room_id'));
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $orders = $query->latest()->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Lấy danh sách đơn dịch vụ thành công.',
            'data' => $orders,
        ]);
    }

    public function bookingHistory(int $booking_id): JsonResponse
    {
        $booking = Booking::findOrFail($booking_id);
        Gate::authorize('view', $booking);

        $orders = $booking->serviceOrders()->with([
            'items.service:id,name,unit',
            'bookingRoom.room:id,room_number',
            'room:id,room_number',
        ])->latest()->orderByDesc('id')->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    /**
     * Tạo đơn đặt dịch vụ (Room Service Order) gắn với booking_room_id.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'booking_room_id' => 'nullable|exists:booking_rooms,id',
            'room_id' => 'nullable|exists:rooms,id',
            'items' => 'required|array|min:1',
            'items.*.service_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1',
            'charge_to_room' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        $order = DB::transaction(function () use ($request, $validated) {
            $booking = Booking::lockForUpdate()->findOrFail($validated['booking_id']);
            Gate::authorize('update', $booking);

            abort_unless($booking->status === 'checked_in', 409, 'Đơn chưa nhận phòng hoặc đã kết thúc lưu trú.');

            [$bookingRoomId, $roomId] = $this->resolveOrderRoom($request, $booking, $validated);

            $order = ServiceOrder::create([
                'order_code' => 'SO-' . date('Ymd') . '-' . strtoupper(Str::random(5)),
                'booking_id' => $booking->id,
                'booking_room_id' => $bookingRoomId,
                'room_id' => $roomId,
                'total_amount' => 0,
                'status' => 'pending',
                'charge_to_room' => $validated['charge_to_room'] ?? true,
                'is_paid' => false,
                'notes' => $validated['notes'] ?? null,
            ]);

            $total = 0;
            foreach ($validated['items'] as $itemData) {
                $service = Service::lockForUpdate()->find($itemData['service_id']) ?? abort(422, 'Dịch vụ không còn phục vụ. Vui lòng chọn lại.');
                abort_unless((bool) $service->is_available, 422, "Dịch vụ {$service->name} hiện ngừng phục vụ.");

                $quantity = (int) $itemData['quantity'];
                $unitPrice = (float) $service->price;
                $subtotal = round($unitPrice * $quantity, 2);
                $total += $subtotal;

                ServiceOrderItem::create([
                    'service_order_id' => $order->id,
                    'service_id' => $service->id,
                    'quantity' => $quantity,
                    'price_at_order' => $unitPrice,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'amount' => $subtotal,
                ]);
            }

            $order->update(['total_amount' => $total]);

            return $order->load(['items.service', 'booking.room', 'bookingRoom.room', 'room']);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Tạo đơn dịch vụ thành công.',
            'data' => $order,
        ], 201);
    }

    /**
     * Xác thực và suy ra (booking_room_id, room_id) thuộc booking đang lưu trú.
     */
    private function resolveOrderRoom(Request $request, Booking $booking, array $validated): array
    {
        $bookingRooms = $booking->bookingRooms()->lockForUpdate()->get();
        $hasBookingRoomId = !empty($validated['booking_room_id']);
        $hasRoomId = !empty($validated['room_id']);

        if ($bookingRooms->isNotEmpty()) {
            if ($hasBookingRoomId) {
                $bookingRoom = $bookingRooms->firstWhere('id', (int) $validated['booking_room_id']);
                abort_unless(
                    $bookingRoom !== null && strtolower((string) $bookingRoom->status) === 'occupied',
                    422,
                    'Phòng đặt không thuộc đơn hoặc chưa nhận phòng.'
                );
                if ($hasRoomId) {
                    abort_unless(
                        (int) $validated['room_id'] === (int) $bookingRoom->room_id,
                        422,
                        'Phòng không khớp với booking_room_id.'
                    );
                }

                return [$bookingRoom->id, $bookingRoom->room_id];
            }

            if ($hasRoomId) {
                $bookingRoom = $bookingRooms->first(
                    fn ($br) => (int) $br->room_id === (int) $validated['room_id']
                        && strtolower((string) $br->status) === 'occupied'
                );
                abort_unless($bookingRoom !== null, 422, 'Phòng đang ở phải thuộc đơn đặt phòng.');

                return [$bookingRoom->id, $bookingRoom->room_id];
            }

            abort_if($request->is('api/staff/service-orders'), 422, 'Phòng đang ở phải thuộc đơn đặt phòng.');

            $bookingRoom = $bookingRooms->first(fn ($br) => strtolower((string) $br->status) === 'occupied');
            abort_unless($bookingRoom !== null, 422, 'Đơn đặt phòng chưa có phòng nào đang lưu trú.');

            return [$bookingRoom->id, $bookingRoom->room_id];
        }

        abort_if($hasBookingRoomId, 422, 'Đơn đặt phòng này không có phân phòng chi tiết.');

        if ($hasRoomId) {
            abort_unless(
                (int) $validated['room_id'] === (int) $booking->room_id,
                422,
                'Phòng đang ở phải thuộc đơn đặt phòng.'
            );
        } elseif ($request->is('api/staff/service-orders')) {
            abort(422, 'Phòng đang ở phải thuộc đơn đặt phòng.');
        }

        return [null, $booking->room_id];
    }

    /**
     * Cập nhật trạng thái đơn dịch vụ theo luồng tiến một chiều.
     * `delivered` và `cancelled` là trạng thái kết thúc, không thể lùi hoặc chuyển đổi thêm.
     */
    public function updateStatus(Request $request, int $id, InvoiceCalculationService $calculator): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,confirmed,in_progress,delivered,cancelled',
        ]);

        $order = DB::transaction(function () use ($id, $validated, $calculator) {
            $lookup = ServiceOrder::findOrFail($id);
            $booking = Booking::lockForUpdate()->findOrFail($lookup->booking_id);
            $invoice = Invoice::where('booking_id', $booking->id)->lockForUpdate()->first();
            $order = ServiceOrder::lockForUpdate()->findOrFail($id);

            abort_if(
                in_array($booking->status, ['checked_out', 'cancelled'], true),
                409,
                'Đơn đặt phòng đã checkout hoặc đã hủy, không thể cập nhật đơn dịch vụ.'
            );

            $currentStatus = (string) $order->status;
            $nextStatus = (string) $validated['status'];

            if (in_array($currentStatus, ['delivered', 'cancelled'], true)) {
                abort(
                    422,
                    "Đơn dịch vụ đã ở trạng thái kết thúc ({$currentStatus}), không thể chuyển sang {$nextStatus}."
                );
            }

            $allowedNext = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
            abort_unless(
                in_array($nextStatus, $allowedNext, true),
                422,
                "Không thể chuyển trạng thái đơn dịch vụ từ '{$currentStatus}' sang '{$nextStatus}'."
            );

            if ($nextStatus === 'cancelled') {
                abort_if($order->is_paid, 422, 'Đơn dịch vụ đã thanh toán riêng, không thể hủy.');
                abort_if(
                    $this->invoiceLockedForServiceMutation($invoice),
                    409,
                    'Hóa đơn của đặt phòng đã thanh toán hoặc đã đóng, không thể hủy đơn dịch vụ.'
                );
            }

            $order->update(['status' => $nextStatus]);

            if ($nextStatus === 'cancelled' && $invoice) {
                $calculator->syncUnpaidOpenInvoice($booking, $invoice);
            }

            return $order->fresh();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật trạng thái đơn dịch vụ thành công.',
            'data' => $order,
        ]);
    }

    /**
     * Điều chỉnh đơn dịch vụ sau khi đã giao (thao tác riêng của Quản lý/Admin, bắt buộc ghi lý do & audit log).
     */
    public function postDeliveryAdjustment(Request $request, int $id, InvoiceCalculationService $calculator): JsonResponse
    {
        $validated = $request->validate([
            'reason'          => 'required|string|max:500',
            'action'          => 'sometimes|in:cancel,adjust_amount',
            'adjusted_amount' => 'required_if:action,adjust_amount|nullable|numeric|min:0',
        ]);

        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 3) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Lý do điều chỉnh sau giao hàng phải có ít nhất 3 ký tự.',
                'errors'  => ['reason' => ['Lý do điều chỉnh sau giao hàng phải có ít nhất 3 ký tự.']],
            ], 422);
        }

        $action = $validated['action'] ?? 'cancel';
        $actorId = $request->user()?->id;
        $ipAddress = $request->ip();

        $order = DB::transaction(function () use ($id, $validated, $reason, $action, $actorId, $ipAddress, $calculator) {
            $lookup = ServiceOrder::findOrFail($id);
            $booking = Booking::lockForUpdate()->findOrFail($lookup->booking_id);
            $invoice = Invoice::where('booking_id', $booking->id)->lockForUpdate()->first();
            $order = ServiceOrder::lockForUpdate()->findOrFail($id);

            abort_if(
                in_array($booking->status, ['checked_out', 'cancelled'], true),
                409,
                'Đặt phòng đã checkout hoặc đã hủy, không thể điều chỉnh đơn dịch vụ.'
            );
            abort_unless(
                $order->status === 'delivered',
                422,
                'Thao tác này chỉ áp dụng cho đơn dịch vụ ở trạng thái đã giao (delivered).'
            );
            abort_if(
                $order->is_paid,
                409,
                'Đơn dịch vụ đã thanh toán riêng, không thể điều chỉnh tại đây.'
            );

            abort_if(
                $this->invoiceLockedForServiceMutation($invoice),
                409,
                'Hóa đơn của đặt phòng đã thanh toán hoặc đã đóng, không thể điều chỉnh đơn dịch vụ.'
            );

            $oldSnapshot = [
                'status'       => $order->status,
                'total_amount' => (string) $order->total_amount,
                'notes'        => $order->notes,
            ];

            $existingNotes = trim((string) $order->notes);
            $auditNote = "[Điều chỉnh sau giao hàng ({$action}): {$reason}]";
            $updatedNotes = $existingNotes !== '' ? "{$existingNotes}\n{$auditNote}" : $auditNote;

            $updates = ['notes' => $updatedNotes];
            if ($action === 'cancel') {
                $updates['status'] = 'cancelled';
            } else {
                $updates['total_amount'] = round((float) $validated['adjusted_amount'], 2);
            }

            $order->update($updates);
            $freshOrder = $order->fresh();

            if ($invoice) {
                $calculator->syncUnpaidOpenInvoice($booking, $invoice);
            }

            DB::table('audit_logs')->insert([
                'actor_id'    => $actorId,
                'action'      => 'service_order.post_delivery_adjustment',
                'entity_type' => 'service_order',
                'entity_id'   => $order->id,
                'old_value'   => json_encode($oldSnapshot, JSON_UNESCAPED_UNICODE),
                'new_value'   => json_encode([
                    'adjustment_action' => $action,
                    'status'            => $freshOrder->status,
                    'total_amount'      => (string) $freshOrder->total_amount,
                    'reason'            => $reason,
                ], JSON_UNESCAPED_UNICODE),
                'ip_address'  => $ipAddress,
                'created_at'  => now(),
            ]);

            return $freshOrder;
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã ghi nhận điều chỉnh sau giao hàng.',
            'data'    => $order,
        ]);
    }

    /**
     * Thanh toán riêng cho một đơn dịch vụ (khi khách không muốn tính gộp vào hóa đơn phòng).
     */
    public function pay(Request $request, int $id, InvoiceCalculationService $calculator): JsonResponse
    {
        $validated = $request->validate([
            'payment_method' => 'required|in:cash,credit_card,bank_transfer,vnpay,momo',
            'transaction_code' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        [$order, $payment] = DB::transaction(function () use ($id, $validated, $calculator) {
            $lookup = ServiceOrder::findOrFail($id);
            $booking = Booking::lockForUpdate()->findOrFail($lookup->booking_id);
            $invoice = Invoice::where('booking_id', $booking->id)->lockForUpdate()->first();
            $order = ServiceOrder::lockForUpdate()->findOrFail($id);

            abort_if(
                in_array($booking->status, ['checked_out', 'cancelled'], true),
                409,
                'Đặt phòng đã checkout hoặc đã hủy, không thể thanh toán riêng đơn dịch vụ.'
            );
            abort_if(
                $order->status === 'cancelled',
                422,
                'Đơn dịch vụ đã hủy, không thể thanh toán.'
            );
            abort_if($order->is_paid, 422, 'Đơn dịch vụ này đã được thanh toán trước đó.');
            $wasChargeToRoom = (bool) $order->charge_to_room;
            abort_if(
                $wasChargeToRoom && $this->invoiceLockedForServiceMutation($invoice),
                409,
                'Hóa đơn của đặt phòng đã phát sinh thanh toán hoặc đã đóng, không thể tách đơn dịch vụ ra trả riêng.'
            );

            $order->update([
                'is_paid' => true,
                'charge_to_room' => false, // Đã thanh toán riêng nên tách khỏi hóa đơn phòng
            ]);

            $payment = Payment::create([
                'service_order_id' => $order->id,
                'amount' => $order->total_amount,
                'payment_method' => $validated['payment_method'],
                'transaction_code' => $validated['transaction_code'] ?? null,
                'status' => 'success',
                'notes' => $validated['notes'] ?? 'Thanh toán trực tiếp đơn dịch vụ ' . $order->order_code,
            ]);

            if ($invoice && $wasChargeToRoom) {
                $calculator->syncUnpaidOpenInvoice($booking, $invoice);
            }

            return [$order->fresh(), $payment];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Thanh toán đơn dịch vụ thành công.',
            'data' => [
                'order' => $order,
                'payment' => $payment,
            ],
        ]);
    }

    private function invoiceLockedForServiceMutation(?Invoice $invoice): bool
    {
        if (!$invoice) {
            return false;
        }

        return $invoice->closed_at !== null
            || in_array($invoice->status, ['paid', 'partially_paid'], true)
            || $invoice->payments()->where('status', 'success')->exists();
    }
}
