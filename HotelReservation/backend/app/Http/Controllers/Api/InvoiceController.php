<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\BookingLifecycleService;
use App\Services\InvoiceCalculationService;
use App\Services\LateCheckoutService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class InvoiceController extends Controller
{
    public function __construct(
        protected InvoiceCalculationService $calculationService,
        protected LateCheckoutService $lateCheckoutService
    ) {}

    /**
     * Xem trước bảng kê hóa đơn chi tiết (Preview Invoice) trước khi xuất hóa đơn.
     */
    public function preview(Request $request, int $bookingId): JsonResponse
    {
        $request->validate([
            'checkout_time'    => 'nullable|date',
            'other_surcharges' => 'nullable|numeric|min:0',
        ]);

        $booking = Booking::with([
            'room',
            'bookingRooms.room',
            'bookingRooms.roomNights',
            'serviceOrders.items.service',
            'invoice',
        ])->findOrFail($bookingId);

        Gate::authorize('view', $booking);

        $checkoutTime = $request->filled('checkout_time') 
            ? Carbon::parse($request->query('checkout_time')) 
            : now();

        $hasExplicitSurcharges = $request->exists('other_surcharges')
            && $request->query('other_surcharges') !== null
            && $request->query('other_surcharges') !== '';

        $otherSurcharges = $hasExplicitSurcharges
            ? (float) $request->query('other_surcharges')
            : (float) ($booking->invoice?->other_surcharges ?? 0.0);

        $previewData = $this->calculationService->calculateBookingCharges($booking, $checkoutTime, $otherSurcharges);
        $previewData['blocking_service_orders'] = app(\App\Services\BookingLifecycleService::class)->getCheckoutBlockers($booking);

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã tính bảng kê hóa đơn.',
            'data'    => $previewData,
        ]);
    }

    /**
     * API tính toán phụ thu trả phòng muộn độc lập.
     */
    public function calculateLateCheckout(Request $request, int $bookingId): JsonResponse
    {
        $booking = Booking::with(['room', 'bookingRooms.room'])->findOrFail($bookingId);

        $checkoutTime = $request->filled('checkout_time') 
            ? Carbon::parse($request->input('checkout_time')) 
            : now();

        $result = $this->lateCheckoutService->calculate($booking, $checkoutTime);

        $data = [
            'booking_id'              => $booking->id,
            'check_out_date'          => $booking->check_out_date,
            'simulated_checkout_time' => $checkoutTime->toDateTimeString(),
            'result'                  => $result,
        ];

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã tính phụ thu trả phòng muộn.',
            'data'    => $data,
            ...$data,
        ]);
    }

    /**
     * Sinh hoặc cập nhật hóa đơn chính thức cho Booking.
     * Lưu chi tiết vào INVOICE_ITEMS cho từng đêm, dịch vụ theo phòng và phụ thu phát sinh.
     */
    public function generate(Request $request, int $bookingId): JsonResponse
    {
        $validated = $request->validate([
            'checkout_time'    => 'nullable|date',
            'other_surcharges' => 'nullable|numeric|min:0',
            'notes'            => 'nullable|string',
        ]);

        $checkoutTime = !empty($validated['checkout_time'])
            ? Carbon::parse($validated['checkout_time'])
            : now();

        $hasExplicitSurcharges = array_key_exists('other_surcharges', $validated)
            && $validated['other_surcharges'] !== null;

        $invoice = DB::transaction(function () use ($bookingId, $validated, $checkoutTime, $hasExplicitSurcharges) {
            $booking = Booking::with([
                'room',
                'bookingRooms.room',
                'bookingRooms.roomNights',
                'serviceOrders.items.service',
            ])->lockForUpdate()->findOrFail($bookingId);

            $existing = Invoice::where('booking_id', $booking->id)->lockForUpdate()->first();
            if ($existing) {
                abort_if(
                    $existing->closed_at !== null || $existing->status === 'cancelled',
                    409,
                    'Hóa đơn đã đóng hoặc đã hủy, không thể cập nhật.'
                );
            }

            $otherSurcharges = $hasExplicitSurcharges
                ? (float) $validated['other_surcharges']
                : (float) ($existing?->other_surcharges ?? 0.0);

            $calc = $this->calculationService->calculateBookingCharges($booking, $checkoutTime, $otherSurcharges);
            $charges = $calc['charges'];

            $totalPaid = $existing
                ? (float) $existing->payments()->where('status', 'success')->sum('amount')
                : 0.0;

            abort_if(
                $totalPaid > (float) $charges['total_amount'] + 0.005,
                409,
                'Tổng hóa đơn mới thấp hơn số tiền đã thu. Vui lòng xử lý hoàn tiền trước khi giảm tổng hóa đơn.'
            );

            if ($charges['total_amount'] <= 0 || $totalPaid >= $charges['total_amount'] - 0.005) {
                $status = 'paid';
                $paidAt = $existing?->paid_at ?? now();
            } elseif ($totalPaid > 0) {
                $status = 'partially_paid';
                $paidAt = null;
            } else {
                $status = 'unpaid';
                $paidAt = null;
            }

            $attributes = [
                'room_charges'       => $charges['room_charges'],
                'service_charges'    => $charges['service_charges'],
                'late_checkout_fee'  => $charges['late_checkout_fee'],
                'other_surcharges'   => $charges['other_surcharges'],
                'deposit_deducted'   => $charges['deposit_deducted'],
                'tax_amount'         => $charges['tax_amount'],
                'total_amount'       => $charges['total_amount'],
                'status'             => $status,
                'paid_at'            => $paidAt,
                'issued_at'          => $existing?->issued_at ?? now(),
                'quoted_checkout_at' => $checkoutTime,
                'notes'              => $validated['notes'] ?? ($existing?->notes),
            ];

            if ($existing) {
                $existing->update($attributes);
                $invoice = $existing;
            } else {
                $invoice = Invoice::create([
                    'booking_id'   => $booking->id,
                    'invoice_code' => 'INV-' . date('Ymd') . '-' . strtoupper(Str::random(5)),
                    ...$attributes,
                ]);
            }

            $this->calculationService->syncInvoiceItems($invoice, $calc['invoice_items']);

            return $invoice->load(['booking.room', 'booking.bookingRooms.room', 'payments', 'items']);
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Tạo hóa đơn thành công.',
            'data'    => $invoice,
        ]);
    }

    /**
     * Ghi nhận thanh toán cho Hóa đơn (hỗ trợ tiền mặt, chuyển khoản, thẻ, ví điện tử).
     */
    public function recordPayment(Request $request, int $id, BookingLifecycleService $lifecycle): JsonResponse
    {
        $validated = $request->validate([
            'amount'           => 'required|numeric|min:1',
            'payment_method'   => 'required|in:cash,credit_card,bank_transfer,vnpay,momo',
            'transaction_code' => 'required|string|max:100',
            'notes'            => 'nullable|string',
        ]);

        $txCode = trim($validated['transaction_code']);
        if ($txCode === '') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Mã giao dịch không được để trống.',
                'errors'  => ['transaction_code' => ['Mã giao dịch không được để trống.']],
            ], 422);
        }

        $result = DB::transaction(function () use ($id, $validated, $txCode, $lifecycle) {
            $invoiceRef = Invoice::select(['id', 'booking_id'])->findOrFail($id);
            $booking = Booking::lockForUpdate()->findOrFail($invoiceRef->booking_id);
            $invoice = Invoice::whereKey($id)->lockForUpdate()->firstOrFail();

            abort_if(
                $invoice->status === 'cancelled' || $invoice->closed_at !== null,
                409,
                'Hóa đơn đã đóng hoặc đã hủy, không thể ghi nhận thanh toán.'
            );
            abort_unless(
                $booking->status === 'checked_in',
                409,
                'Chỉ có thể ghi nhận thanh toán hóa đơn khi khách đã nhận phòng.'
            );

            $existingPayment = Payment::where('transaction_code', $txCode)->first();
            if ($existingPayment) {
                $sameInvoice = (int) $existingPayment->invoice_id === (int) $invoice->id;
                $sameAmount = abs((float) $existingPayment->amount - (float) $validated['amount']) < 0.005;
                $sameMethod = $existingPayment->payment_method === $validated['payment_method'];

                abort_if(
                    !$sameInvoice || !$sameAmount || !$sameMethod,
                    409,
                    'Mã giao dịch đã được sử dụng cho giao dịch thanh toán khác.'
                );

                return [
                    'invoice' => $invoice->fresh(['payments', 'items']),
                    'payment' => $existingPayment,
                ];
            }

            $lifecycle->assertInvoiceMatchesBookingRoomCharges($booking, $invoice);
            $lifecycle->assertNoServiceDriftForPayment($booking, $invoice);

            $totalPaid = (float) $invoice->payments()->where('status', 'success')->sum('amount');
            $remaining = max(0.0, round((float) $invoice->total_amount - $totalPaid, 2));

            abort_if($remaining <= 0, 409, 'Hóa đơn đã được thanh toán đủ, không thể ghi nhận thêm thanh toán.');
            abort_if(
                (float) $validated['amount'] > $remaining + 0.005,
                422,
                'Số tiền thanh toán vượt quá số dư còn lại của hóa đơn.'
            );

            $payment = Payment::create([
                'invoice_id'       => $invoice->id,
                'amount'           => $validated['amount'],
                'payment_method'   => $validated['payment_method'],
                'transaction_code' => $txCode,
                'status'           => 'success',
                'notes'            => $validated['notes'] ?? null,
            ]);

            $newTotalPaid = $totalPaid + (float) $validated['amount'];

            if ($newTotalPaid >= (float) $invoice->total_amount - 0.005) {
                $invoice->update([
                    'status'  => 'paid',
                    'paid_at' => $invoice->paid_at ?? now(),
                ]);
            } else {
                $invoice->update([
                    'status' => 'partially_paid',
                ]);
            }

            return [
                'invoice' => $invoice->fresh(['payments', 'items']),
                'payment' => $payment,
            ];
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Ghi nhận thanh toán thành công.',
            'data'    => [
                'invoice'     => $result['invoice'],
                'new_payment' => $result['payment'],
            ],
        ]);
    }

    /**
     * Đóng hóa đơn & Hoàn tất thủ tục Check-out.
     * Chặn đóng hóa đơn khi chưa thu đủ (BR rule).
     * Khi đóng, chuyển booking thành 'checked_out' và các phòng thành 'dirty'.
     */
    public function closeInvoice(Request $request, int $id, BookingLifecycleService $lifecycle): JsonResponse
    {
        $validated = $request->validate([
            'checkout_time' => 'nullable|date',
        ]);

        return DB::transaction(function () use ($request, $id, $validated, $lifecycle) {
            $invoiceRef = Invoice::select(['id', 'booking_id'])->findOrFail($id);
            $booking = Booking::lockForUpdate()->findOrFail($invoiceRef->booking_id);
            $invoice = Invoice::whereKey($id)->lockForUpdate()->firstOrFail();

            $totalPaid = (float) $invoice->payments()->where('status', 'success')->sum('amount');

            if ($totalPaid < (float) $invoice->total_amount) {
                return response()->json([
                    'status'       => 'error',
                    'message'      => 'Hóa đơn chưa được thanh toán đủ số tiền. Không thể đóng hóa đơn.',
                    'total_amount' => $invoice->total_amount,
                    'paid_amount'  => $totalPaid,
                    'remaining'    => round($invoice->total_amount - $totalPaid, 2),
                ], 422);
            }

            if ($booking->status === 'checked_out' && $invoice->closed_at !== null) {
                return response()->json([
                    'status'  => 'success',
                    'message' => 'Đã đóng hóa đơn và hoàn tất thủ tục Check-out cho khách.',
                    'data'    => $invoice->fresh(['booking.room', 'booking.bookingRooms.room', 'items']),
                ]);
            }

            abort_unless(
                $booking->status === 'checked_in',
                409,
                'Đơn đặt phòng không ở trạng thái đang lưu trú.'
            );

            $rooms = $lifecycle->roomsForUpdate($booking);
            abort_if(
                $rooms->isEmpty() || $rooms->contains(fn ($room) => strtolower((string) $room->status) !== 'occupied'),
                409,
                'Trạng thái phòng đã thay đổi.'
            );

            $checkoutTime = !empty($validated['checkout_time'])
                ? Carbon::parse($validated['checkout_time'])
                : now();

            $lifecycle->finalizeCheckout(
                $booking,
                $invoice,
                $rooms,
                $checkoutTime,
                $request->user()?->id
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Đã đóng hóa đơn và hoàn tất thủ tục Check-out cho khách.',
                'data'    => $invoice->fresh(['booking.room', 'booking.bookingRooms.room', 'items']),
            ]);
        });
    }

    /**
     * GET /api/invoices
     * Lấy danh sách toàn bộ hóa đơn (hỗ trợ lọc theo status, search theo mã, khách hàng, SĐT).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Invoice::with([
            'booking.room',
            'booking.bookingRooms.room',
            'payments',
            'items',
        ]);

        $user = $request->user();
        abort_if(!$user, 401, 'Chưa xác thực.');
        if ($user->isGuest()) {
            $query->whereHas('booking', fn ($bq) => $bq->whereNotNull('user_id')->where('user_id', $user->id));
        }

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = trim($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_code', 'like', "%{$search}%")
                  ->orWhereHas('booking', function ($bq) use ($search) {
                      $bq->where('booking_code', 'like', "%{$search}%")
                         ->orWhere('guest_name', 'like', "%{$search}%")
                         ->orWhere('guest_phone', 'like', "%{$search}%");
                  });
            });
        }

        $invoices = $query->orderBy('created_at', 'desc')->get();

        // Gắn thêm các trường tiện ích tương thích với Frontend Staff Billing
        $invoices->transform(function ($invoice) {
            $invoice->booking_code = $invoice->booking?->booking_code;
            $invoice->guest_name = $invoice->booking?->guest_name;
            $invoice->guest_phone = $invoice->booking?->guest_phone;
            $invoice->room_number = $invoice->booking?->room?->room_number 
                ?? $invoice->booking?->bookingRooms?->pluck('room.room_number')->filter()->join(', ');
            return $invoice;
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Lấy danh sách hóa đơn thành công.',
            'data'    => $invoices,
        ], 200);
    }

    /**
     * GET /api/invoices/{id}
     * Lấy chi tiết 1 hóa đơn kèm danh sách invoice_items từng phòng và lịch sử thanh toán.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $invoice = Invoice::with([
            'booking.room',
            'booking.bookingRooms.room',
            'booking.serviceOrders.items.service',
            'items.room',
            'items.bookingRoom.room',
            'payments',
        ])->find($id);

        if (!$invoice) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy hóa đơn.',
            ], 404);
        }

        Gate::authorize('view', $invoice);

        $invoice->booking_code = $invoice->booking?->booking_code;
        $invoice->guest_name = $invoice->booking?->guest_name;
        $invoice->guest_phone = $invoice->booking?->guest_phone;
        $invoice->room_number = $invoice->booking?->room?->room_number 
            ?? $invoice->booking?->bookingRooms?->pluck('room.room_number')->filter()->join(', ');

        return response()->json([
            'status'  => 'success',
            'message' => 'Chi tiết hóa đơn.',
            'data'    => $invoice,
        ], 200);
    }
}
