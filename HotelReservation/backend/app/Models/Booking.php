<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Booking extends Model
{
    use HasFactory;

    protected $table = 'bookings';

    protected $fillable = [
        'booking_code',
        'room_id',
        'user_id',
        'guest_name',
        'guest_phone',
        'guest_email',
        'guests',
        'check_in_date',
        'check_out_date',
        'check_in',
        'check_out',
        'actual_checkout_at',
        'total_room_amount',
        'total_nights',
        'total_price',
        'deposit_amount',
        'deposit_paid_amount',
        'deposit_received_at',
        'deposit_status',
        'status',
        'notes',
    ];

    protected $casts = [
        'check_in_date'      => 'date:Y-m-d',
        'check_out_date'     => 'date:Y-m-d',
        'check_in'           => 'date:Y-m-d',
        'check_out'          => 'date:Y-m-d',
        'actual_checkout_at' => 'datetime',
        'deposit_received_at' => 'datetime',
        'total_room_amount'   => 'decimal:2',
        'total_price'         => 'decimal:2',
        'deposit_amount'      => 'decimal:2',
        'deposit_paid_amount' => 'decimal:2',
        'guests'              => 'integer',
    ];

    protected $appends = ['deposit_status'];

    public function getDepositStatusAttribute(): string
    {
        $required = (float) ($this->attributes['deposit_amount'] ?? 0);
        $paid = $this->confirmedDepositAmount();

        if ($paid <= 0) {
            return $required > 0 ? 'unpaid' : 'not_required';
        }

        return $paid + 0.005 >= $required ? 'paid' : 'partially_paid';
    }

    public function confirmedDepositAmount(): float
    {
        return $this->deposit_received_at
            ? (float) ($this->deposit_paid_amount ?? 0)
            : 0.0;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function bookingRooms(): HasMany
    {
        return $this->hasMany(BookingRoom::class, 'booking_id');
    }

    public function roomNights(): HasManyThrough
    {
        return $this->hasManyThrough(RoomNight::class, BookingRoom::class, 'booking_id', 'booking_room_id');
    }
    
    public function serviceOrders(): HasMany
    {
        return $this->hasMany(ServiceOrder::class, 'booking_id');
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class, 'booking_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class, 'booking_id');
    }

    public function housekeepingTasks(): HasMany
    {
        return $this->hasMany(HousekeepingTask::class, 'booking_id');
    }
    
    public function scopeForRoom(Builder $query, int $roomId): Builder
    {
        return $query->where(fn (Builder $match) => $match
            ->where('room_id', $roomId)
            ->orWhereHas('bookingRooms', fn (Builder $rooms) => $rooms->where('room_id', $roomId)));
    }

    public static function overdueCheckoutCutoffDate(): string
    {
        $timezone = config('app.timezone', 'Asia/Ho_Chi_Minh');
        $now = now()->timezone($timezone);

        return $now->format('H:i:s') >= '12:00:00'
            ? $now->toDateString()
            : $now->copy()->subDay()->toDateString();
    }

    public function scopeOverdueCheckedInForArrival(Builder $query, string $arrivalDate, string $today): Builder
    {
        if ($arrivalDate > $today) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('status', 'checked_in')
            ->whereDate('check_out_date', '<=', self::overdueCheckoutCutoffDate());
    }

    public function scopeOverlappingStay(Builder $query, string $checkIn, string $checkOut): Builder
    {
        $today = now()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->toDateString();
        $cutoffDate = self::overdueCheckoutCutoffDate();

        return $query->where(function (Builder $overlap) use ($checkIn, $checkOut, $today, $cutoffDate): void {
            $overlap->where(function (Builder $range) use ($checkIn, $checkOut): void {
                $range->whereIn('status', ['pending', 'confirmed', 'checked_in'])
                    ->whereDate('check_in_date', '<', $checkOut)
                    ->whereDate('check_out_date', '>', $checkIn);
            });

            if ($checkIn <= $today) {
                $overlap->orWhere(function (Builder $overdue) use ($cutoffDate): void {
                    $overdue->where('status', 'checked_in')
                        ->whereDate('check_out_date', '<=', $cutoffDate);
                });
            }
        });
    }
}
