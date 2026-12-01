<?php

namespace App\Http\Controllers\Api;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Room;
use App\Services\BookingCreationService;
use App\Services\BookingLifecycleService;
use App\Services\ReservationPricing;
use App\Services\InvoiceCalculationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffBookingController
{
    public function index(Request $request): JsonResponse
    {
        $query = Booking::with(['room', 'bookingRooms.room'])->latest('id');
        if ($request->filled('search')) {
            $search = '%'.trim($request->query('search')).'%';
            $query->where(fn ($match) => $match
                ->where('booking_code', 'like', $search)
                ->orWhere('guest_name', 'like', $search)
                ->orWhere('guest_phone', 'like', $search)
                ->orWhereHas('room', fn ($room) => $room->where('room_number', 'like', $search))
                ->orWhereHas('bookingRooms.room', fn ($room) => $room->where('room_number', 'like', $search)));
        }
        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('check_in_date')) {
            $query->whereDate('check_in_date', '>=', $request->query('check_in_date'));
        }

        return $this->success($query->get());
    }

    public function show(int $id): JsonResponse
    {
        return $this->success(Booking::with(['room', 'bookingRooms.room'])->findOrFail($id));
    }

    public function store(Request $request, BookingCreationService $creationService): JsonResponse
    {
        $data = $request->validate([
            'guest_name'     => 'required|string|max:255',
            'guest_phone'    => 'required|string|max:20',
            'guest_email'    => 'nullable|email|max:255',
            'notes'          => 'nullable|string',
            'guests'         => 'nullable|integer|min:1',
            'room_ids'       => 'required|array|min:1',
            'room_ids.*'     => 'required|integer|distinct|exists:rooms,id',
            'check_in_date'  => 'required|date|after_or_equal:today',
            'check_out_date' => 'required|date|after:check_in_date',
        ]);

        $start = Carbon::parse($data['check_in_date'])->startOfDay();
        $end = Carbon::parse($data['check_out_date'])->startOfDay();

        $booking = $creationService->create($data['room_ids'], $start, $end, [
            'guest_name'         => $data['guest_name'],
            'guest_phone'        => $data['guest_phone'],
            'guest_email'        => $data['guest_email'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'guests'             => $data['guests'] ?? null,
            'set_legacy_room_id' => false,
        ]);

        return $this->success($booking, 201);
    }

    public function confirmDeposit(int $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {
            $booking = Booking::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($booking->status, ['pending', 'confirmed']) && $booking->deposit_amount > 0,
                409, 'Đơn này không thể xác nhận thu cọc.');

            $requiredDeposit = (float) $booking->deposit_amount;
            $alreadyPaid = $booking->confirmedDepositAmount();

            if (!$booking->deposit_received_at || $alreadyPaid + 0.005 < $requiredDeposit) {
                $booking->forceFill([
                    'deposit_received_at' => $booking->deposit_received_at ?? now()->startOfSecond(),
                    'deposit_paid_amount' => $requiredDeposit,
                ])->save();
            }

            return $this->success($booking->load(['room', 'bookingRooms.room']));
        });
    }

    public function checkIn(int $id, BookingLifecycleService $lifecycle): JsonResponse
    {
        return $this->success($lifecycle->checkIn($id));
    }

    public function preview(Request $request, int $id, InvoiceCalculationService $calculator): JsonResponse
    {
        $validated = $request->validate([
            'checkout_time'    => 'nullable|date',
            'other_surcharges' => 'nullable|numeric|min:0',
        ]);

        $booking = Booking::with([
            'room',
            'bookingRooms.room',
            'bookingRooms.roomNights',
            'serviceOrders.items.service',
            'invoice.payments',
        ])->findOrFail($id);
        abort_unless($booking->status === 'checked_in', 409, 'Đơn chưa nhận phòng.');
        $time = $request->filled('checkout_time')
            ? Carbon::parse($request->query('checkout_time'))
            : now();

        $hasExplicitSurcharges = $request->exists('other_surcharges')
            && $request->query('other_surcharges') !== null
            && $request->query('other_surcharges') !== '';
        $overrideSurcharges = $hasExplicitSurcharges ? (float) $validated['other_surcharges'] : null;

        return $this->success($this->checkoutCalculation($booking, $time, $calculator, $overrideSurcharges)['charges']);
    }

    public function checkout(
        Request $request,
        int $id,
        InvoiceCalculationService $calculator,
        BookingLifecycleService $lifecycle
    ): JsonResponse {
        $data = $request->validate([
            'amount'           => 'required|numeric|min:0|decimal:0,2',
            'payment_method'   => 'required|in:cash,credit_card,bank_transfer,vnpay,momo',
            'transaction_code' => 'nullable|string|max:100',
            'checkout_time'    => 'nullable|date',
            'other_surcharges' => 'nullable|numeric|min:0',
        ]);

        return DB::transaction(function () use ($request, $id, $data, $calculator, $lifecycle) {
            $booking = Booking::lockForUpdate()->findOrFail($id);
            $invoice = $booking->invoice()->lockForUpdate()->first();
            if ($booking->status === 'checked_out' && $invoice?->status === 'paid') {
                return $this->success($invoice->load('payments', 'items'));
            }
            abort_unless($booking->status === 'checked_in', 409, 'Đơn chưa nhận phòng.');
            $rooms = $lifecycle->roomsForUpdate($booking);
            abort_if($rooms->isEmpty() || $rooms->contains(fn ($room) => $room->status !== 'occupied'), 409,
                'Trạng thái phòng đã thay đổi.');

            $booking->load(['room', 'bookingRooms.room', 'bookingRooms.roomNights', 'serviceOrders.items.service']);
            $booking->setRelation('invoice', $invoice);
            $time = !empty($data['checkout_time']) ? Carbon::parse($data['checkout_time']) : now();
            $overrideSurcharges = (array_key_exists('other_surcharges', $data) && $data['other_surcharges'] !== null)
                ? (float) $data['other_surcharges']
                : null;
            $calc = $this->checkoutCalculation($booking, $time, $calculator, $overrideSurcharges);
            $charges = $calc['charges'];

            abort_if(
                (float) ($charges['paid_amount'] ?? 0) > (float) $charges['total_amount'] + 0.005,
                409,
                'Tổng hóa đơn mới thấp hơn số tiền đã thu. Vui lòng xử lý hoàn tiền trước khi hoàn tất checkout.'
            );

            abort_if(abs($charges['remaining'] - (float) $data['amount']) >= 0.005, 409,
                'Số tiền đã thay đổi. Hãy mở lại hóa đơn để kiểm tra.');

            $invoiceFields = collect($charges)->only([
                'room_charges', 'service_charges', 'late_checkout_fee', 'other_surcharges',
                'deposit_deducted', 'tax_amount', 'total_amount',
            ])->all();

            if (!$invoice) {
                $invoice = Invoice::create([
                    ...$invoiceFields,
                    'booking_id'   => $booking->id,
                    'invoice_code' => 'INV-' . now()->format('Ymd') . '-' . Str::upper(Str::random(8)),
                    'issued_at'    => now(),
                ]);
            } elseif ($invoice->closed_at === null) {
                $invoice->update($invoiceFields);
            }

            if ($calc['invoice_items'] !== null) {
                $calculator->syncInvoiceItems($invoice, $calc['invoice_items']);
            }

            if ($charges['remaining'] > 0) {
                $txCode = !empty($data['transaction_code']) ? trim($data['transaction_code']) : null;
                if ($txCode !== null) {
                    $existingPayment = Payment::where('transaction_code', $txCode)->first();
                    if ($existingPayment) {
                        abort(409, 'Mã giao dịch đã được sử dụng cho giao dịch thanh toán khác.');
                    }
                }
                $invoice->payments()->create([
                    'amount'           => $charges['remaining'],
                    'payment_method'   => $data['payment_method'],
                    'transaction_code' => $txCode,
                    'status'           => 'success',
                ]);
            }

            $lifecycle->finalizeCheckout($booking, $invoice, $rooms, $time, $request->user()?->id);

            return $this->success($invoice->load(['payments', 'items']));
        });
    }

    private function checkoutCalculation(
        Booking $booking,
        Carbon $time,
        InvoiceCalculationService $calculator,
        ?float $overrideSurcharges = null
    ): array {
        $invoice = $booking->invoice;
        if ($invoice) {
            abort_if($invoice->status === 'cancelled', 409, 'Hóa đơn đã bị hủy.');
        }

        $paid = $invoice ? (float) $invoice->payments()->where('status', 'success')->sum('amount') : 0.0;
        $hasPayments = $paid > 0.005 || ($invoice && in_array($invoice->status, ['paid', 'partially_paid'], true));

        if ($invoice && $invoice->closed_at !== null) {
            $charges = $invoice->only([
                'room_charges', 'service_charges', 'late_checkout_fee', 'other_surcharges',
                'deposit_deducted', 'tax_amount', 'total_amount',
            ]);
            $invoiceItems = null;
        } else {
            $surcharges = (!$hasPayments && $overrideSurcharges !== null)
                ? $overrideSurcharges
                : (float) ($invoice?->other_surcharges ?? 0.0);
            $calculated = $calculator->calculateBookingCharges(
                $booking,
                $time,
                $surcharges
            );
            $charges = $calculated['charges'];
            $invoiceItems = $calculated['invoice_items'];
        }

        $charges['has_payments'] = $hasPayments;
        $charges['paid_amount'] = round($paid, 2);
        $charges['remaining'] = max(0, round((float) $charges['total_amount'] - $paid, 2));
        $charges['blocking_service_orders'] = app(BookingLifecycleService::class)->getCheckoutBlockers($booking);

        return [
            'charges'       => $charges,
            'invoice_items' => $invoiceItems,
        ];
    }

    private function success(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $data], $status);
    }
}
