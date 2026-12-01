<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\HousekeepingEvent;
use App\Models\InvoiceItem;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\ServiceOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class RoomManagementRules
{
    public function relatedBookings(Room $room): Builder
    {
        return Booking::where(function ($q) use ($room) {
            $q->where('room_id', $room->id)
                ->orWhereHas('bookingRooms', fn ($br) => $br->where('room_id', $room->id)
                    ->orWhereHas('roomNights', fn ($rn) => $rn->where('room_id', $room->id)));
        });
    }

    public function historyReasons(Room $room): array
    {
        $reasons = [];
        if ($room->bookings()->exists()) $reasons[] = 'Phòng đã có đơn đặt phòng.';
        if ($room->bookingRooms()->exists()) $reasons[] = 'Phòng đã được phân cho đơn đặt phòng.';
        if (RoomNight::where('room_id', $room->id)->orWhereHas('bookingRoom', fn ($q) => $q->where('room_id', $room->id))->exists()) {
            $reasons[] = 'Phòng đã có thông tin lưu trú theo đêm.';
        }
        if (ServiceOrder::where('room_id', $room->id)
            ->orWhereHas('bookingRoom', fn ($q) => $q->where('room_id', $room->id))
            ->orWhereHas('booking', fn ($q) => $q->where('room_id', $room->id))->exists()) {
            $reasons[] = 'Phòng đã có đơn dịch vụ.';
        }
        if (InvoiceItem::where('room_id', $room->id)->orWhereHas('bookingRoom', fn ($q) => $q->where('room_id', $room->id))->exists()) {
            $reasons[] = 'Phòng đã có chi tiết hóa đơn.';
        }
        if ($room->housekeepingTasks()->exists()) $reasons[] = 'Phòng đã có công việc buồng phòng.';
        if (HousekeepingEvent::whereHas('task', fn ($q) => $q->where('room_id', $room->id))->exists()) {
            $reasons[] = 'Phòng đã có nhật ký buồng phòng.';
        }
        return $reasons;
    }

    public function operationReasons(Room $room): array
    {
        $reasons = [];
        if ($room->status === 'occupied') $reasons[] = 'Phòng đang có khách.';
        foreach ($this->relatedBookings($room)->whereIn('status', ['pending', 'confirmed', 'checked_in'])->get() as $booking) {
            $reasons[] = "Đơn {$booking->booking_code} chưa hoàn tất; cần xử lý đơn kể cả khi ngày nhận phòng ở tương lai hoặc đã qua.";
        }
        return $reasons;
    }

    public function priceReasons(Room $room): array
    {
        $reasons = [];
        foreach ($this->relatedBookings($room)->with('bookingRooms.roomNights')->get() as $booking) {
            $links = $booking->bookingRooms;
            $safe = $links->isNotEmpty();
            $charges = 0.0;
            foreach ($links as $link) {
                // Both calculators need the booking-room base snapshot, including late checkout.
                $safe = $safe && $link->price_per_night !== null && $link->total_room_amount !== null
                    && $link->check_in_date !== null && $link->check_out_date !== null;
                if ($link->roomNights->isNotEmpty()) {
                    foreach ($link->roomNights as $night) {
                        $safe = $safe && $night->rate_applied !== null;
                        $charges += $night->effectiveRate();
                    }
                } elseif ($safe) {
                    $in = Carbon::parse($link->check_in_date);
                    $out = Carbon::parse($link->check_out_date);
                    [$quote] = ReservationPricing::quote($in, $out, (float) $link->price_per_night);
                    $charges += abs($quote - (float) $link->total_room_amount) < 0.005
                        ? $quote : $in->diffInDays($out) * (float) $link->price_per_night;
                }
            }
            if ((int) $booking->room_id === $room->id) {
                // A zero total or all-cancelled links still enters a current-Room fallback.
                $safe = $safe && $charges > 0 && $links->contains(fn ($br) => strtolower($br->status) !== 'cancelled');
            }
            if (!$safe) $reasons[] = "Cần đối soát thông tin giá của đơn {$booking->booking_code} trước khi đổi giá phòng.";
        }
        return $reasons;
    }

    public function capabilities(Room $room): array
    {
        $operations = $this->operationReasons($room);
        $identity = array_merge($this->historyReasons($room), $operations);
        $deactivate = $operations;
        if ($room->housekeepingTasks()->whereIn('status', ['pending', 'in_progress'])->exists()) {
            $deactivate[] = 'Còn công việc buồng phòng chưa hoàn tất.';
        }
        $delete = $this->deleteReasons($room);
        $price = $this->priceReasons($room);
        return [
            'can_change_identity' => !$identity,
            'can_change_floor' => !$operations,
            'can_change_price' => !$price,
            'can_deactivate' => !$deactivate,
            'can_reactivate' => true,
            'can_delete' => !$delete,
            'reasons' => ['identity' => $identity, 'floor' => $operations, 'price' => $price, 'deactivate' => $deactivate, 'delete' => $delete],
        ];
    }

    public function deleteReasons(Room $room): array
    {
        // Invoice/payment and service-item records require these ancestors; none may be removed.
        $reasons = $this->historyReasons($room);
        if ($room->status === 'occupied') $reasons[] = 'Phòng đang có khách.';
        return $reasons;
    }

    public function assertAllowed(Room $room, array $reasons, string $action): void
    {
        abort_if((bool) $reasons, 409, "Phòng {$room->room_number} — {$action}: " . implode(' ', $reasons));
    }
}
