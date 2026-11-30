<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomTypeImage extends Model
{
    protected $fillable = [
        'room_type_id',
        'path',
        'alt_text',
        'sort_order',
        'is_primary',
    ];

    protected $hidden = [
        'path',
    ];

    protected $appends = [
        'url',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_primary' => 'boolean',
        ];
    }

    public function getUrlAttribute(): string
    {
        return url("/api/room-types/{$this->room_type_id}/images/{$this->id}/file")
            . '?v=' . ($this->updated_at?->getTimestamp() ?? time());
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class, 'room_type_id');
    }
}
