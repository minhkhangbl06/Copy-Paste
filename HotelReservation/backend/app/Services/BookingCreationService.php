<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Room;
use App\Models\RoomNight;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingCreationService
{
    public function create(array $roomIds, Carbon $checkIn, Carbon $checkOut, array $attributes): Booking
    {
        $roomIds = array_values(array_unique(array_map('intval', $roomIds)));
        $start = $checkIn->copy()->startOfDay();
        $end = $checkOut->copy()->startOfDay();
        $nights = $start->diffInDays($end);

        if ($nights < 1) {
            throw ValidationException::withMessages([
                'check_out_date' => 'Thời gian lưu trú tối thiểu là 1 đêm.',
            ]);
        }

        if ($nights > ReservationPricing::MAX_STAY_NIGHTS) {
            throw ValidationException::withMessages([
                'check_out_date' => 'Thời gian lưu trú tối đa là ' . ReservationPricing::MAX_STAY_NIGHTS . ' đêm.',
            ]);
        }

        $guestCount = isset($attributes['guests']) && $attributes['guests'] !== null
            ? (int) $attributes['guests']
            : null;

        return DB::transaction(function () use ($roomIds, $start, $end, $attributes, $guestCount) {
            $rooms = Room::with('roomType')
                ->whereKey($roomIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            abort_unless($rooms->count() === count($roomIds), 409, 'Danh sách phòng đã thay đổi.');

            $this->assertRoomsCapacity($rooms->values(), $guestCount);

            $bookingTotalAmount = 0.0;
            $bookingDepositAmount = 0.0;
            $roomPlans = [];

            foreach ($roomIds as $roomId) {
                $room = $rooms->get($roomId);
                if (!$room || !$room->is_active || $room->status === 'maintenance') {
                    $label = $room ? $room->room_number : (string) $roomId;
                    abort(409, "Phòng {$label} hiện không hoạt động hoặc đang bảo trì.");
                }

                if ($this->hasRoomConflict($roomId, $start, $end)) {
                    abort(409, "Phòng {$room->room_number} đã có người đặt trong khoảng thời gian này.");
                }

                $nightlyList = ReservationPricing::nightlyRates($start, $end, (float) $room->price_per_night);
                [$totalRoomAmount, $depositAmount] = ReservationPricing::quote($start, $end, (float) $room->price_per_night);

                $bookingTotalAmount += $totalRoomAmount;
                $bookingDepositAmount += $depositAmount;

                $roomPlans[] = [
                    'room'         => $room,
                    'nightly_list' => $nightlyList,
                    'room_total'   => $totalRoomAmount,
                ];
            }

            $booking = Booking::create([
                'booking_code'      => 'BK-' . now()->format('Ymd') . '-' . Str::upper(Str::random(8)),
                'user_id'           => $attributes['user_id'] ?? null,
                'room_id'           => !empty($attributes['set_legacy_room_id']) ? $roomIds[0] : null,
                'guest_name'        => $attributes['guest_name'],
                'guest_phone'       => $attributes['guest_phone'],
                'guest_email'       => $attributes['guest_email'] ?? null,
                'guests'            => $guestCount,
                'notes'             => $attributes['notes'] ?? null,
                'check_in_date'     => $start->toDateString(),
                'check_out_date'    => $end->toDateString(),
                'total_room_amount' => round($bookingTotalAmount, 2),
                'deposit_amount'    => round($bookingDepositAmount, 2),
                'status'            => 'confirmed',
            ]);

            foreach ($roomPlans as $plan) {
                $room = $plan['room'];
                $bookingRoom = BookingRoom::create([
                    'booking_id'        => $booking->id,
                    'room_id'           => $room->id,
                    'check_in_date'     => $start->toDateString(),
                    'check_out_date'    => $end->toDateString(),
                    'price_per_night'   => $room->price_per_night,
                    'total_room_amount' => $plan['room_total'],
                    'status'            => 'reserved',
                ]);

                foreach ($plan['nightly_list'] as $night) {
                    RoomNight::where('room_id', $room->id)
                        ->whereDate('stay_date', $night['stay_date'])
                        ->where('status', 'released')
                        ->delete();

                    RoomNight::create([
                        'booking_room_id' => $bookingRoom->id,
                        'room_id'         => $room->id,
                        'stay_date'       => $night['stay_date'],
                        'rate_applied'    => $night['rate'],
                        'rate'            => $night['rate'],
                        'price'           => $night['rate'],
                        'status'          => 'reserved',
                    ]);
                }
            }

            return $booking->load(['room', 'bookingRooms.room', 'bookingRooms.roomNights']);
        });
    }

    public function assertRoomsCapacity(Collection $rooms, ?int $guestCount): void
    {
        if ($guestCount === null || $guestCount <= 0) {
            return;
        }

        $totalCapacity = (int) $rooms->sum(
            fn (Room $room) => max(1, (int) ($room->roomType?->max_guests ?? 2))
        );

        if ($totalCapacity < $guestCount) {
            throw ValidationException::withMessages([
                'guests' => "Số khách ({$guestCount}) vượt quá tổng sức chứa của các phòng đã chọn ({$totalCapacity} khách).",
            ]);
        }
    }

    public function hasRoomConflict(int $roomId, Carbon $checkIn, Carbon $checkOut, ?int $excludeBookingId = null): bool
    {
        $inStr = $checkIn->toDateString();
        $outStr = $checkOut->toDateString();

        $nightConflict = RoomNight::where('room_id', $roomId)
            ->whereIn('status', ['reserved', 'occupied'])
            ->whereDate('stay_date', '>=', $inStr)
            ->whereDate('stay_date', '<', $outStr)
            ->whereHas('bookingRoom.booking', function ($q) use ($excludeBookingId) {
                $q->whereIn('status', ['pending', 'confirmed', 'checked_in']);
                if ($excludeBookingId !== null) {
                    $q->where('id', '!=', $excludeBookingId);
                }
            })
            ->exists();

        if ($nightConflict) {
            return true;
        }

        $brConflict = BookingRoom::where('room_id', $roomId)
            ->whereIn('status', ['reserved', 'occupied'])
            ->whereDate('check_in_date', '<', $outStr)
            ->whereDate('check_out_date', '>', $inStr)
            ->whereHas('booking', function ($q) use ($excludeBookingId) {
                $q->whereIn('status', ['pending', 'confirmed', 'checked_in']);
                if ($excludeBookingId !== null) {
                    $q->where('id', '!=', $excludeBookingId);
                }
            })
            ->exists();

        if ($brConflict) {
            return true;
        }

        $legacyConflict = Booking::where('room_id', $roomId)
            ->overlappingStay($inStr, $outStr)
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->exists();

        if ($legacyConflict) {
            return true;
        }

        $today = now()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->toDateString();
        if ($inStr <= $today) {
            $overdueConflict = Booking::overdueCheckedInForArrival($inStr, $today)
                ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
                ->where(function ($q) use ($roomId) {
                    $q->where('room_id', $roomId)
                        ->orWhereHas('bookingRooms', fn ($br) => $br->where('room_id', $roomId));
                })
                ->exists();

            if ($overdueConflict) {
                return true;
            }
        }

        return false;
    }
}
