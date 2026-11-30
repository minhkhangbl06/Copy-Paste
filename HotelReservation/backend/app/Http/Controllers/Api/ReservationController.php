<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Services\BookingCreationService;
use App\Services\BookingLifecycleService;
use App\Services\ReservationPricing;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    public function index(Request $request)
    {
        $query = Room::with('roomType.images');

        if ($request->filled('room_type')) {
            $query->where('room_type', $request->query('room_type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $rooms = $query->orderBy('room_number', 'asc')->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Lấy danh sách phòng thành công.',
            'data'    => $rooms
        ], 200);
    }

    public function showRoom($id)
    {
        $room = Room::with('roomType.images')->find($id);

        if (!$room) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy phòng.'
            ], 404);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Chi tiết phòng.',
            'data'    => $room
        ], 200);
    }

    public function getAvailableRooms(Request $request)
    {
        $request->validate([
            'check_in_date'  => 'required|date|after_or_equal:today',
            'check_out_date' => 'required|date|after:check_in_date',
            'room_type'      => 'nullable|string'
        ]);

        $checkIn = Carbon::parse($request->query('check_in_date'))->toDateString();
        $checkOut = Carbon::parse($request->query('check_out_date'))->toDateString();
        $roomType = $request->query('room_type');

        $busyFromNights = RoomNight::whereIn('status', ['reserved', 'occupied'])
            ->whereDate('stay_date', '>=', $checkIn)
            ->whereDate('stay_date', '<', $checkOut)
            ->whereHas('bookingRoom.booking', function ($q) {
                $q->whereIn('status', ['pending', 'confirmed', 'checked_in']);
            })
            ->pluck('room_id')
            ->toArray();

        $busyFromBookingRooms = BookingRoom::whereIn('status', ['reserved', 'occupied'])
            ->whereDate('check_in_date', '<', $checkOut)
            ->whereDate('check_out_date', '>', $checkIn)
            ->whereHas('booking', function ($q) {
                $q->whereIn('status', ['pending', 'confirmed', 'checked_in']);
            })
            ->pluck('room_id')
            ->toArray();

        $busyLegacy = Booking::whereNotNull('room_id')
            ->overlappingStay($checkIn, $checkOut)
            ->pluck('room_id')
            ->toArray();

        $today = now()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->toDateString();
        $overdueRoomIds = [];
        if ($checkIn <= $today) {
            $overdueBookingIds = Booking::overdueCheckedInForArrival($checkIn, $today)->pluck('id');
            if ($overdueBookingIds->isNotEmpty()) {
                $overdueLegacy = Booking::whereIn('id', $overdueBookingIds)->whereNotNull('room_id')->pluck('room_id')->toArray();
                $overdueLinks = BookingRoom::whereIn('booking_id', $overdueBookingIds)->pluck('room_id')->toArray();
                $overdueRoomIds = array_merge($overdueLegacy, $overdueLinks);
            }
        }

        $bookedRoomIds = array_unique(array_merge($busyFromNights, $busyFromBookingRooms, $busyLegacy, $overdueRoomIds));

        $availableRooms = Room::with('roomType.images')
            ->where('is_active', true)
            ->whereNotIn('id', $bookedRoomIds)
            ->where('status', '!=', 'maintenance')
            ->when($roomType, function ($q) use ($roomType) {
                $q->where('room_type', $roomType);
            })
            ->orderBy('room_number', 'asc')
            ->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Tra cứu phòng trống thành công.',
            'data'    => [
                'check_in_date'  => $checkIn,
                'check_out_date' => $checkOut,
                'count'          => $availableRooms->count(),
                'rooms'          => $availableRooms
            ]
        ], 200);
    }

    public function createBooking(Request $request, BookingCreationService $creationService)
    {
        if (!$request->has('room_ids') && $request->filled('room_id')) {
            $request->merge(['room_ids' => [(int) $request->input('room_id')]]);
        }

        $validated = $request->validate([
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

        $checkIn = Carbon::parse($validated['check_in_date'])->startOfDay();
        $checkOut = Carbon::parse($validated['check_out_date'])->startOfDay();
        $user = $request->user();
        abort_if(!$user, 401, 'Chưa xác thực.');

        try {
            $booking = $creationService->create($validated['room_ids'], $checkIn, $checkOut, [
                'user_id'            => $user->id,
                'guest_name'         => $validated['guest_name'],
                'guest_phone'        => $validated['guest_phone'],
                'guest_email'        => $validated['guest_email'] ?? null,
                'notes'              => $validated['notes'] ?? null,
                'guests'             => $validated['guests'] ?? null,
                'set_legacy_room_id' => true,
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Đặt phòng thành công.',
                'data'    => $booking,
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        }
    }

    public function showBooking(Request $request, $id)
    {
        $booking = Booking::with([
            'room',
            'bookingRooms.room',
            'bookingRooms.roomNights',
            'serviceOrders.items.service',
            'invoice.items',
            'invoice.payments',
        ])->find($id);

        if (!$booking) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy đơn đặt phòng.'
            ], 404);
        }

        Gate::authorize('view', $booking);

        return response()->json([
            'status'  => 'success',
            'message' => 'Chi tiết đơn đặt phòng.',
            'data'    => $booking
        ], 200);
    }

    public function updateBooking(Request $request, $id, BookingCreationService $creationService)
    {
        $request->validate([
            'room_id'        => 'sometimes|required|integer|exists:rooms,id',
            'room_ids'       => 'sometimes|required|array|min:1',
            'room_ids.*'     => 'required|integer|distinct|exists:rooms,id',
            'check_in_date'  => 'sometimes|required|date',
            'check_out_date' => 'sometimes|required|date',
            'guests'         => 'sometimes|required|integer|min:1',
            'guest_name'     => 'sometimes|required|string|max:255',
            'guest_phone'    => 'sometimes|required|string|max:20',
            'guest_email'    => 'nullable|email|max:255',
            'notes'          => 'nullable|string',
        ]);

        try {
            $updated = DB::transaction(function () use ($request, $id, $creationService) {
                $booking = Booking::with('bookingRooms')->lockForUpdate()->find($id);

                if (!$booking) {
                    abort(404, 'Không tìm thấy đơn đặt phòng.');
                }

                Gate::authorize('update', $booking);

                if (in_array($booking->status, ['checked_in', 'checked_out', 'cancelled'], true)) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Không thể sửa đơn ở trạng thái ' . $booking->status,
                    ], 400);
                }

                $currentRoomIds = $booking->bookingRooms->isNotEmpty()
                    ? $booking->bookingRooms->pluck('room_id')->map(fn ($v) => (int) $v)->values()->all()
                    : array_values(array_filter([(int) $booking->room_id]));

                if ($request->has('room_ids')) {
                    $roomIds = array_values(array_unique(array_map('intval', $request->input('room_ids'))));
                } elseif ($request->filled('room_id')) {
                    $roomIds = [(int) $request->input('room_id')];
                } else {
                    $roomIds = $currentRoomIds;
                }

                $checkIn = Carbon::parse($request->input('check_in_date') ?? $booking->check_in_date)->startOfDay();
                $checkOut = Carbon::parse($request->input('check_out_date') ?? $booking->check_out_date)->startOfDay();
                $today = now()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->startOfDay();
                if ($request->has('check_in_date') && $checkIn->lt($today)) {
                    throw ValidationException::withMessages([
                        'check_in_date' => 'Ngày nhận phòng không được nhỏ hơn ngày hôm nay.',
                    ]);
                }
                if ($checkIn->gte($checkOut)) {
                    throw ValidationException::withMessages([
                        'check_out_date' => 'Ngày trả phòng phải sau ngày nhận phòng.',
                    ]);
                }
                if ($checkIn->diffInDays($checkOut) > ReservationPricing::MAX_STAY_NIGHTS) {
                    throw ValidationException::withMessages([
                        'check_out_date' => 'Thời gian lưu trú tối đa là ' . ReservationPricing::MAX_STAY_NIGHTS . ' đêm.',
                    ]);
                }

                $effectiveGuests = $request->has('guests')
                    ? ($request->input('guests') !== null ? (int) $request->input('guests') : null)
                    : ($booking->guests !== null ? (int) $booking->guests : null);

                $contactFields = [
                    'guest_name'  => $request->input('guest_name', $booking->guest_name),
                    'guest_phone' => $request->input('guest_phone', $booking->guest_phone),
                    'guest_email' => $request->input('guest_email', $booking->guest_email),
                    'notes'       => $request->input('notes', $booking->notes),
                    'guests'      => $effectiveGuests,
                ];

                $sortedCurrent = $currentRoomIds;
                $sortedRequested = $roomIds;
                sort($sortedCurrent);
                sort($sortedRequested);

                $roomsOrDatesChanged = $sortedRequested !== $sortedCurrent
                    || $checkIn->toDateString() !== $booking->check_in_date->toDateString()
                    || $checkOut->toDateString() !== $booking->check_out_date->toDateString();

                if (!$roomsOrDatesChanged) {
                    if ($request->has('guests') && $effectiveGuests !== null) {
                        $currentRooms = Room::with('roomType')->whereKey($currentRoomIds)->lockForUpdate()->get();
                        $creationService->assertRoomsCapacity($currentRooms, $effectiveGuests);
                    }
                    $booking->update($contactFields);

                    return $booking->fresh(['room', 'bookingRooms.room', 'bookingRooms.roomNights']);
                }

                $invoice = $booking->invoice()->lockForUpdate()->first();
                if (
                    $invoice
                    && ($invoice->closed_at !== null || in_array($invoice->status, ['paid', 'partially_paid'], true) || $invoice->payments()->where('status', 'success')->exists())
                ) {
                    throw new \RuntimeException('Đơn đặt phòng đã có hóa đơn thanh toán hoặc đã đóng, không thể đổi phòng/ngày.');
                }

                $rooms = Room::with('roomType')->whereKey($roomIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $creationService->assertRoomsCapacity($rooms->values(), $effectiveGuests);

                $bookingTotalAmount = 0.0;
                $bookingDepositAmount = 0.0;
                $roomPlans = [];

                foreach ($roomIds as $roomId) {
                    $room = $rooms->get($roomId);
                    if (!$room || !$room->is_active || $room->status === 'maintenance') {
                        throw new \RuntimeException('Phòng được chọn không hoạt động hoặc đang bảo trì.');
                    }

                    if ($creationService->hasRoomConflict($roomId, $checkIn, $checkOut, $booking->id)) {
                        throw new \RuntimeException('Phòng đã có người đặt trong thời gian sửa đổi này.');
                    }

                    $nightlyList = ReservationPricing::nightlyRates($checkIn, $checkOut, (float) $room->price_per_night);
                    [$totalRoomAmount, $depositAmount] = ReservationPricing::quote($checkIn, $checkOut, (float) $room->price_per_night);

                    $bookingTotalAmount += $totalRoomAmount;
                    $bookingDepositAmount += $depositAmount;

                    $roomPlans[] = [
                        'room'         => $room,
                        'nightly_list' => $nightlyList,
                        'room_total'   => $totalRoomAmount,
                    ];
                }

                RoomNight::whereHas('bookingRoom', function ($q) use ($booking) {
                    $q->where('booking_id', $booking->id);
                })->delete();
                BookingRoom::where('booking_id', $booking->id)->delete();

                $newDepositRequired = round($bookingDepositAmount, 2);

                $booking->update([
                    ...$contactFields,
                    'room_id'           => $roomIds[0],
                    'check_in_date'     => $checkIn->toDateString(),
                    'check_out_date'    => $checkOut->toDateString(),
                    'total_room_amount' => round($bookingTotalAmount, 2),
                    'deposit_amount'    => $newDepositRequired,
                ]);

                foreach ($roomPlans as $plan) {
                    $room = $plan['room'];
                    $bookingRoom = BookingRoom::create([
                        'booking_id'        => $booking->id,
                        'room_id'           => $room->id,
                        'check_in_date'     => $checkIn->toDateString(),
                        'check_out_date'    => $checkOut->toDateString(),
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

                if ($invoice && $invoice->status !== 'cancelled' && $invoice->closed_at === null) {
                    $booking->load(['room', 'bookingRooms.room', 'bookingRooms.roomNights', 'serviceOrders.items.service']);
                    $calculator = app(\App\Services\InvoiceCalculationService::class);
                    $checkoutAt = $invoice->quoted_checkout_at ? Carbon::parse($invoice->quoted_checkout_at) : now();
                    $calc = $calculator->calculateBookingCharges($booking, $checkoutAt, (float) ($invoice->other_surcharges ?? 0.0));
                    $charges = $calc['charges'];

                    $invoice->update([
                        'room_charges'      => $charges['room_charges'],
                        'service_charges'   => $charges['service_charges'],
                        'late_checkout_fee' => $charges['late_checkout_fee'],
                        'other_surcharges'  => $charges['other_surcharges'],
                        'deposit_deducted'  => $charges['deposit_deducted'],
                        'tax_amount'        => $charges['tax_amount'],
                        'total_amount'      => $charges['total_amount'],
                        'status'            => $charges['total_amount'] <= 0 ? 'paid' : 'unpaid',
                    ]);
                    $calculator->syncInvoiceItems($invoice, $calc['invoice_items']);
                }

                return $booking->fresh(['room', 'bookingRooms.room', 'bookingRooms.roomNights']);
            });

            if ($updated instanceof \Illuminate\Http\JsonResponse) {
                return $updated;
            }

            return response()->json([
                'status'  => 'success',
                'message' => 'Cập nhật đơn đặt phòng thành công.',
                'data'    => $updated,
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 409);
        }
    }

    public function cancelBooking(int $id, BookingLifecycleService $lifecycle)
    {
        return response()->json([
            'status'  => 'success',
            'message' => 'Hủy đặt phòng thành công.',
            'data'    => $lifecycle->cancel($id),
        ], 200);
    }

    public function indexBookings(Request $request)
    {
        $query = Booking::with(['room', 'bookingRooms.room']);

        $user = $request->user();
        abort_if(!$user, 401, 'Chưa xác thực.');
        if ($user->isGuest()) {
            $query->whereNotNull('user_id')->where('user_id', $user->id);
        }

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('check_in_date')) {
            $query->whereDate('check_in_date', '>=', $request->query('check_in_date'));
        }

        if ($request->filled('search')) {
            $search = trim($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('booking_code', 'like', "%{$search}%")
                  ->orWhere('guest_name', 'like', "%{$search}%")
                  ->orWhere('guest_phone', 'like', "%{$search}%")
                  ->orWhereHas('room', function ($rq) use ($search) {
                      $rq->where('room_number', 'like', "%{$search}%");
                  })
                  ->orWhereHas('bookingRooms.room', function ($rq) use ($search) {
                      $rq->where('room_number', 'like', "%{$search}%");
                  });
            });
        }

        $bookings = $query->orderBy('created_at', 'desc')->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Lấy danh sách đặt phòng thành công.',
            'data'    => $bookings
        ], 200);
    }

    public function checkIn(int $id, BookingLifecycleService $lifecycle)
    {
        $booking = $lifecycle->checkIn($id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Check-in thành công cho khách ' . $booking->guest_name . '.',
            'data'    => $booking,
        ], 200);
    }

    public function checkOut(Request $request, int $id, BookingLifecycleService $lifecycle)
    {
        $checkoutTime = $request->filled('actual_checkout_at')
            ? Carbon::parse($request->input('actual_checkout_at'))
            : now();

        $booking = $lifecycle->checkOutWithPaidInvoice($id, $checkoutTime, $request->user()?->id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Check-out thành công cho đơn ' . $booking->booking_code . '.',
            'data'    => $booking,
        ], 200);
    }

    private function hasRoomConflict(int $roomId, Carbon $checkIn, Carbon $checkOut, ?int $excludeBookingId = null): bool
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
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->overlappingStay($inStr, $outStr)
            ->exists();

        if ($legacyConflict) {
            return true;
        }

        $today = now()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->toDateString();

        return Booking::forRoom($roomId)
            ->overdueCheckedInForArrival($inStr, $today)
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->exists();
    }
}