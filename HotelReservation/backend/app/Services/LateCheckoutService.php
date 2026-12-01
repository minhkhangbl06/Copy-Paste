<?php

namespace App\Services;

use App\Models\Booking;
use Carbon\Carbon;

class LateCheckoutService
{
    /**
     * Tính phụ thu trả phòng muộn cho một Booking.
     * Quy tắc chuẩn:
     * - Giờ checkout quy định: 12:00 trưa ngày check_out_date.
     * - Ân hạn (Grace period): 30 phút (trước 12:30 không tính phí).
     * - 12:30 -> 15:00: Phụ thu 30% giá phòng 1 đêm.
     * - 15:00 -> 18:00: Phụ thu 50% giá phòng 1 đêm.
     * - Sau 18:00: Phụ thu 100% giá phòng 1 đêm (thêm 1 đêm).
     */
    public function calculate(Booking $booking, ?Carbon $actualCheckoutTime = null): array
    {
        $timezone = config('app.timezone', 'Asia/Ho_Chi_Minh');
        $actualCheckoutTime = ($actualCheckoutTime ?? now())->copy()->timezone($timezone);
        $checkoutDate = Carbon::parse($booking->check_out_date)->toDateString();
        $standardCheckout = Carbon::createFromFormat('Y-m-d H:i:s', "{$checkoutDate} 12:00:00", $timezone);

        // Ưu tiên tổng giá phòng đã chốt trong booking_rooms (trừ phòng đã hủy); fallback sang room cho đơn cũ.
        $nightlyPrice = null;

        if ($booking->relationLoaded('bookingRooms') && $booking->bookingRooms->isNotEmpty()) {
            $activeRooms = $booking->bookingRooms->filter(
                fn ($br) => strtolower((string) $br->status) !== 'cancelled'
            );
            if ($activeRooms->isNotEmpty()) {
                $nightlyPrice = (float) $activeRooms->sum('price_per_night');
            }
        } elseif ($booking->exists && method_exists($booking, 'bookingRooms')) {
            try {
                $activeQuery = $booking->bookingRooms()->whereRaw('LOWER(status) != ?', ['cancelled']);
                if ($activeQuery->exists()) {
                    $nightlyPrice = (float) $activeQuery->sum('price_per_night');
                }
            } catch (\Throwable) {}
        }

        if ($nightlyPrice === null) {
            $nightlyPrice = $booking->room?->price_per_night !== null
                ? (float) $booking->room->price_per_night
                : (float) ($booking->total_room_amount > 0 ? $booking->total_room_amount : 500000);
        }

        if ($actualCheckoutTime->lte($standardCheckout->copy()->addMinutes(30))) {
            return [
                'is_late'      => false,
                'minutes_late' => max(0, (int) $standardCheckout->diffInMinutes($actualCheckoutTime)),
                'fee_rate'     => 0,
                'late_fee'     => 0.0,
                'note'         => 'Trả phòng đúng giờ hoặc trong thời gian ân hạn 30 phút.',
            ];
        }

        $minutesLate = (int) $standardCheckout->diffInMinutes($actualCheckoutTime);

        if ($actualCheckoutTime->lte($standardCheckout->copy()->addHours(3))) {
            $rate = 0.30;
            $fee = round($nightlyPrice * $rate, 2);
            $note = 'Trả phòng từ 12:30 - 15:00: Phụ thu 30% tiền phòng 1 đêm.';
        } elseif ($actualCheckoutTime->lte($standardCheckout->copy()->addHours(6))) {
            $rate = 0.50;
            $fee = round($nightlyPrice * $rate, 2);
            $note = 'Trả phòng từ 15:00 - 18:00: Phụ thu 50% tiền phòng 1 đêm.';
        } else {
            $rate = 1.00;
            $fee = round($nightlyPrice * $rate, 2);
            $note = 'Trả phòng sau 18:00: Phụ thu 100% tiền phòng 1 đêm.';
        }

        return [
            'is_late'       => true,
            'minutes_late'  => $minutesLate,
            'fee_rate'      => $rate,
            'nightly_price' => $nightlyPrice,
            'late_fee'      => $fee,
            'note'          => $note,
        ];
    }
}
