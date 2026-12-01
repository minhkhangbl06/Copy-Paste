<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\ServiceOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class BookingLifecycleService
{
    public function checkIn(int $bookingId): Booking
    {
        return DB::transaction(function () use ($bookingId) {
            $booking = Booking::lockForUpdate()->findOrFail($bookingId);
            abort_unless(
                in_array($booking->status, ['pending', 'confirmed'], true),
                409,
                'Đơn này không thể nhận phòng.'
            );
            $timezone = config('app.timezone', 'Asia/Ho_Chi_Minh');
            $today = now()->timezone($timezone)->toDateString();
            $checkInDate = $booking->check_in_date?->toDateString();
            $checkOutDate = $booking->check_out_date?->toDateString();
            abort_if(
                !$checkInDate || !$checkOutDate || $today < $checkInDate || $today >= $checkOutDate,
                409,
                'Chỉ có thể nhận phòng trong khoảng ngày lưu trú đã đặt. Vui lòng cập nhật ngày lưu trú trước khi check-in.'
            );
            abort_if(
                (float) $booking->deposit_amount > 0
                && (!$booking->deposit_received_at || $booking->confirmedDepositAmount() + 0.005 < (float) $booking->deposit_amount),
                409,
                'Hãy xác nhận thu cọc trước.'
            );

            $links = $booking->bookingRooms()->lockForUpdate()->get();
            abort_if(
                $links->contains(fn ($link) => strtolower((string) $link->status) !== 'reserved'),
                409,
                'Trạng thái phòng trong đơn đã thay đổi.'
            );

            $ids = $links->isEmpty()
                ? array_values(array_filter([$booking->room_id]))
                : $links->pluck('room_id')->all();
            $rooms = Room::whereKey($ids)->orderBy('id')->lockForUpdate()->get();

            abort_if(
                !$ids || $rooms->count() !== count($ids)
                || $rooms->contains(fn ($room) => !$room->is_active || strtolower((string) $room->status) !== 'available'),
                409,
                'Tất cả phòng phải đang hoạt động và sẵn sàng trước khi nhận phòng.'
            );

            Room::whereKey($ids)->update(['status' => 'occupied']);
            if ($links->isNotEmpty()) {
                $booking->bookingRooms()->update(['status' => 'occupied']);
                RoomNight::whereIn('booking_room_id', $links->pluck('id'))->update(['status' => 'occupied']);
            }
            $booking->update(['status' => 'checked_in']);

            return $booking->fresh(['room', 'bookingRooms.room']);
        });
    }

    public function cancel(int $bookingId): array
    {
        return DB::transaction(function () use ($bookingId) {
            $booking = Booking::lockForUpdate()->findOrFail($bookingId);
            Gate::authorize('cancel', $booking);

            abort_unless(
                in_array($booking->status, ['pending', 'confirmed'], true),
                409,
                'Chỉ có thể hủy đơn ở trạng thái pending hoặc confirmed.'
            );

            $invoice = $booking->invoice()->lockForUpdate()->first();
            if ($invoice) {
                $hasInvoicePayments = $invoice->payments()->where('status', 'success')->exists()
                    || in_array($invoice->status, ['paid', 'partially_paid'], true);
                abort_if(
                    $hasInvoicePayments,
                    409,
                    'Đơn đặt phòng đã phát sinh thanh toán hóa đơn, không thể hủy khi chưa xử lý khoản thu.'
                );
                if ($invoice->closed_at === null && $invoice->status !== 'cancelled') {
                    $invoice->update(['status' => 'cancelled']);
                }
            }

            $timezone = config('app.timezone', 'Asia/Ho_Chi_Minh');
            $checkInDateTime = Carbon::createFromFormat(
                'Y-m-d H:i:s',
                $booking->check_in_date->format('Y-m-d') . ' 14:00:00',
                $timezone
            );
            $diffHours = now()->timezone($timezone)->diffInHours($checkInDateTime, false);
            $refundRate = ReservationPricing::refundRate($diffHours);
            $depositPaid = $booking->confirmedDepositAmount();
            $refundAmount = round($depositPaid * $refundRate, 2);

            $booking->update(['status' => 'cancelled']);
            BookingRoom::where('booking_id', $booking->id)->update(['status' => 'cancelled']);
            RoomNight::whereIn('booking_room_id', $booking->bookingRooms()->select('id'))->delete();

            return [
                'booking_id'      => $booking->id,
                'booking_code'    => $booking->booking_code,
                'status'          => $booking->status,
                'hours_remaining' => round($diffHours, 1),
                'refund_rate'     => ($refundRate * 100) . '%',
                'deposit_paid'    => $depositPaid,
                'refund_amount'   => $refundAmount,
            ];
        });
    }

    public function checkOutWithPaidInvoice(int $bookingId, Carbon $checkoutTime, ?int $actorId = null): Booking
    {
        return DB::transaction(function () use ($bookingId, $checkoutTime, $actorId) {
            $booking = Booking::lockForUpdate()->findOrFail($bookingId);
            $invoice = $booking->invoice()->lockForUpdate()->first();

            abort_unless(
                $booking->status === 'checked_in',
                409,
                'Chỉ có thể check-out cho đơn đang ở trạng thái checked_in.'
            );

            $rooms = $this->roomsForUpdate($booking);
            abort_if(
                $rooms->isEmpty() || $rooms->contains(fn ($room) => strtolower((string) $room->status) !== 'occupied'),
                409,
                'Trạng thái phòng đã thay đổi.'
            );

            abort_if(
                !$invoice || $invoice->status === 'cancelled',
                409,
                'Đơn đặt phòng chưa có hóa đơn thanh toán hợp lệ.'
            );

            $totalPaid = (float) $invoice->payments()->where('status', 'success')->sum('amount');
            abort_if(
                $totalPaid < (float) $invoice->total_amount,
                409,
                'Hóa đơn chưa được thanh toán đủ số tiền. Không thể check-out.'
            );

            $this->finalizeCheckout($booking, $invoice, $rooms, $checkoutTime, $actorId);

            return $booking->fresh(['room', 'bookingRooms.room']);
        });
    }

    public function roomsForUpdate(Booking $booking): Collection
    {
        $ids = $booking->bookingRooms()->pluck('room_id')->all();
        if (!$ids && $booking->room_id) {
            $ids = [$booking->room_id];
        }

        return Room::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    public function finalizeCheckout(
        Booking $booking,
        Invoice $invoice,
        Collection $rooms,
        Carbon $checkoutTime,
        ?int $actorId = null
    ): void {
        $this->assertServiceOrdersReadyForCheckout($booking);
        $this->assertInvoiceMatchesBookingRoomCharges($booking, $invoice);
        $this->assertNoUnbilledCharges($booking, $invoice);
        $this->assertLateCheckoutFeeCurrent($booking, $invoice, $checkoutTime);

        $invoice->update([
            'status'    => 'paid',
            'paid_at'   => $invoice->paid_at ?? now(),
            'closed_at' => $invoice->closed_at ?? now(),
        ]);

        $billedOrderIds = $invoice->items()
            ->where('item_type', 'service')
            ->where('reference_type', 'service_order')
            ->whereNotNull('reference_id')
            ->pluck('reference_id')
            ->unique()
            ->all();

        if ($billedOrderIds !== []) {
            ServiceOrder::whereIn('id', $billedOrderIds)->update(['is_paid' => true]);
        }

        $booking->update([
            'status'             => 'checked_out',
            'actual_checkout_at' => $checkoutTime,
        ]);

        $bookingRoomIds = $booking->bookingRooms()->pluck('id');
        if ($bookingRoomIds->isNotEmpty()) {
            $booking->bookingRooms()
                ->where('status', '!=', 'cancelled')
                ->update(['status' => 'checked_out']);
            RoomNight::whereIn('booking_room_id', $bookingRoomIds)->delete();
        }

        foreach ($rooms as $room) {
            $room->update(['status' => 'dirty']);
            $task = $booking->housekeepingTasks()->create([
                'room_id'      => $room->id,
                'task_type'    => 'checkout_clean',
                'status'       => 'pending',
                'notes'        => 'Dọn phòng sau khi khách ' . $booking->guest_name . ' check-out.',
                'scheduled_at' => now(),
            ]);
            $task->events()->create([
                'actor_id'    => $actorId,
                'event_type'  => 'task_created',
                'from_status' => null,
                'to_status'   => 'pending',
                'note'        => 'Khởi tạo công việc dọn dẹp phòng ' . $room->room_number . ' tự động sau khi check-out.',
            ]);
        }
    }

    /**
     * Danh sách các đơn dịch vụ đang cản trở checkout:
     * - Đơn chưa hoàn tất phục vụ hoặc chưa hủy (pending, confirmed, in_progress)
     * - Đơn trả riêng (charge_to_room = false) chưa thanh toán và chưa hủy
     */
    public function getCheckoutBlockers(Booking $booking): array
    {
        $orders = $booking->serviceOrders()
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) {
                $query->whereIn('status', ['pending', 'confirmed', 'in_progress'])
                    ->orWhere(function ($q) {
                        $q->where('charge_to_room', false)
                            ->where('is_paid', false);
                    });
            })
            ->get(['id', 'order_code', 'status', 'charge_to_room', 'is_paid', 'total_amount']);

        $blockers = [];
        foreach ($orders as $order) {
            $unfinished = in_array((string) $order->status, ['pending', 'confirmed', 'in_progress'], true);
            $unpaidSeparate = !(bool) $order->charge_to_room && !(bool) $order->is_paid;

            $reasons = [];
            if ($unfinished) {
                $reasons[] = "chưa hoàn tất phục vụ ({$order->status})";
            }
            if ($unpaidSeparate) {
                $reasons[] = 'trả riêng chưa thanh toán (' . number_format((float) $order->total_amount, 0, ',', '.') . 'đ)';
            }

            $blockers[] = [
                'id'              => $order->id,
                'order_code'      => $order->order_code,
                'status'          => $order->status,
                'charge_to_room'  => (bool) $order->charge_to_room,
                'is_paid'         => (bool) $order->is_paid,
                'total_amount'    => round((float) $order->total_amount, 2),
                'unfinished'      => $unfinished,
                'unpaid_separate' => $unpaidSeparate,
                'reason'          => implode('; ', $reasons),
            ];
        }

        return $blockers;
    }

    public function assertServiceOrdersReadyForCheckout(Booking $booking): void
    {
        $blockers = $this->getCheckoutBlockers($booking);
        if ($blockers === []) {
            return;
        }

        $unfinishedLabels = [];
        $unpaidSeparateLabels = [];

        foreach ($blockers as $blocker) {
            $code = $blocker['order_code'] ?: ('#' . $blocker['id']);
            if ($blocker['unfinished']) {
                $unfinishedLabels[] = "{$code} ({$blocker['status']})";
            }
            if ($blocker['unpaid_separate']) {
                $unpaidSeparateLabels[] = "{$code} (" . number_format((float) $blocker['total_amount'], 0, ',', '.') . 'đ)';
            }
        }

        $parts = [];
        if ($unfinishedLabels !== []) {
            $parts[] = 'Còn đơn dịch vụ chưa hoàn tất phục vụ hoặc chưa hủy: ' . implode(', ', $unfinishedLabels) . '. Vui lòng giao xong hoặc hủy đơn trước khi check-out.';
        }
        if ($unpaidSeparateLabels !== []) {
            $parts[] = 'Còn đơn dịch vụ trả riêng chưa thanh toán: ' . implode(', ', $unpaidSeparateLabels) . '. Vui lòng thu tiền đơn dịch vụ trước khi check-out.';
        }

        abort(409, implode(' ', $parts));
    }

    public function assertInvoiceMatchesBookingRoomCharges(Booking $booking, Invoice $invoice): void
    {
        $expectedRoomCharges = round((float) $booking->total_room_amount, 2);
        $expectedDeposit = round($booking->confirmedDepositAmount(), 2);

        abort_if(
            abs((float) $invoice->room_charges - $expectedRoomCharges) >= 0.005
            || abs((float) $invoice->deposit_deducted - $expectedDeposit) >= 0.005,
            409,
            'Tiền phòng hoặc tiền cọc trên hóa đơn không còn khớp với đơn đặt phòng. Vui lòng cập nhật lại hóa đơn.'
        );

        $roomNightItems = $invoice->items()->where('item_type', 'room_night')->get(['room_id', 'amount']);
        if ($roomNightItems->isNotEmpty()) {
            $itemsTotal = round((float) $roomNightItems->sum('amount'), 2);
            abort_if(
                abs($itemsTotal - $expectedRoomCharges) >= 0.005,
                409,
                'Chi tiết tiền phòng trên hóa đơn không còn khớp với đơn đặt phòng. Vui lòng cập nhật lại hóa đơn.'
            );
        }
    }

    public function assertNoServiceDriftForPayment(Booking $booking, Invoice $invoice): void
    {
        $drift = $this->analyzeServiceOrderDrift($booking, $invoice);

        abort_if(
            $drift['missing_on_invoice'] !== []
            || $drift['removed_or_unbilled_from_invoice'] !== []
            || $drift['amount_mismatches'] !== []
            || ($drift['billed_count'] > 0 && $drift['service_total_mismatch']),
            409,
            'Chi phí dịch vụ trên hóa đơn không còn khớp với trạng thái thực tế (phát sinh dịch vụ mới, đã hủy hoặc điều chỉnh giá). Vui lòng cập nhật lại hóa đơn trước khi thu tiền.'
        );
    }

    private function assertNoUnbilledCharges(Booking $booking, Invoice $invoice): void
    {
        $drift = $this->analyzeServiceOrderDrift($booking, $invoice);

        abort_if(
            $drift['missing_on_invoice'] !== []
            || $drift['removed_or_unbilled_from_invoice'] !== []
            || $drift['amount_mismatches'] !== []
            || $drift['service_total_mismatch'],
            409,
            'Còn dịch vụ phát sinh hoặc thay đổi dịch vụ chưa được cập nhật vào hóa đơn. Vui lòng cập nhật và xử lý phần chênh lệch trước khi đóng.'
        );
    }

    /**
     * Đối chiếu toàn bộ đơn dịch vụ tính vào phòng với hóa đơn hiện tại:
     * kiểm tra thiếu đơn mới, đơn đã hủy/đã tách trả riêng, và chênh lệch số tiền.
     */
    private function analyzeServiceOrderDrift(Booking $booking, Invoice $invoice): array
    {
        $billableOrders = $booking->serviceOrders()
            ->where('charge_to_room', true)
            ->where('is_paid', false)
            ->where('status', '!=', 'cancelled')
            ->get(['id', 'total_amount']);

        $expectedByOrder = [];
        $expectedTotal = 0.0;
        foreach ($billableOrders as $order) {
            $amount = round((float) $order->total_amount, 2);
            $expectedByOrder[(int) $order->id] = $amount;
            $expectedTotal += $amount;
        }

        $billedItems = $invoice->items()
            ->where('item_type', 'service')
            ->where('reference_type', 'service_order')
            ->whereNotNull('reference_id')
            ->get(['reference_id', 'amount']);

        $billedByOrder = [];
        foreach ($billedItems as $item) {
            $orderId = (int) $item->reference_id;
            $billedByOrder[$orderId] = round(($billedByOrder[$orderId] ?? 0.0) + (float) $item->amount, 2);
        }

        $missingOnInvoice = array_keys(array_diff_key($expectedByOrder, $billedByOrder));
        $removedFromInvoice = array_keys(array_diff_key($billedByOrder, $expectedByOrder));

        $amountMismatches = [];
        foreach ($expectedByOrder as $orderId => $expectedAmount) {
            if (isset($billedByOrder[$orderId]) && abs($expectedAmount - $billedByOrder[$orderId]) >= 0.005) {
                $amountMismatches[] = $orderId;
            }
        }

        return [
            'billed_count'                     => count($billedByOrder),
            'missing_on_invoice'               => $missingOnInvoice,
            'removed_or_unbilled_from_invoice' => $removedFromInvoice,
            'amount_mismatches'                => $amountMismatches,
            'service_total_mismatch'           => abs(round($expectedTotal, 2) - (float) $invoice->service_charges) >= 0.005,
        ];
    }

    private function assertLateCheckoutFeeCurrent(Booking $booking, Invoice $invoice, Carbon $checkoutTime): void
    {
        if (!$booking->check_out_date) {
            return;
        }

        $actualLateFee = (float) app(LateCheckoutService::class)->calculate($booking, $checkoutTime)['late_fee'];

        abort_if(
            $actualLateFee > (float) $invoice->late_checkout_fee + 0.005,
            409,
            'Phụ thu trả phòng muộn đã thay đổi theo thời điểm trả phòng thực tế. Vui lòng cập nhật lại hóa đơn và thu phần thiếu trước khi đóng.'
        );
    }
}
