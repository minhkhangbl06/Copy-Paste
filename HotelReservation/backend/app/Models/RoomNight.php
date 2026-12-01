<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomNight extends Model
{
    use HasFactory;

    protected $table = 'room_nights';

    protected $fillable = [
        'booking_room_id',
        'room_id',
        'stay_date',
        'rate_applied',
        'rate',
        'price',
        'status',
    ];

    protected $casts = [
        'stay_date'    => 'date:Y-m-d',
        'rate_applied' => 'decimal:2',
        'rate'         => 'decimal:2',
        'price'        => 'decimal:2',
    ];

    public function bookingRoom(): BelongsTo
    {
        return $this->belongsTo(BookingRoom::class, 'booking_room_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function getRateAppliedAttribute($value): ?string
    {
        $resolved = self::resolveCanonicalRate(
            $value,
            $this->attributes['price'] ?? null,
            $this->attributes['rate'] ?? null
        );

        return $resolved === null ? null : number_format($resolved, 2, '.', '');
    }

    public function effectiveRate(): float
    {
        return (float) ($this->rate_applied ?? 0.0);
    }

    /**
     * Trả về giá đêm chuẩn theo thứ tự ưu tiên: rate_applied > price > rate,
     * bỏ qua giá trị 0 mặc định của schema nếu cột legacy còn giữ giá dương.
     */
    public static function resolveCanonicalRate(mixed $rateApplied, mixed $price = null, mixed $rate = null): ?float
    {
        foreach ([$rateApplied, $price, $rate] as $candidate) {
            if ($candidate !== null && (float) $candidate > 0) {
                return (float) $candidate;
            }
        }

        foreach ([$rateApplied, $price, $rate] as $candidate) {
            if ($candidate !== null) {
                return (float) $candidate;
            }
        }

        return null;
    }
}
