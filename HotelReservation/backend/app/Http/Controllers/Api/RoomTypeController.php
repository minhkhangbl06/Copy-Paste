<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RoomType;
use App\Models\RoomTypeImage;
use App\Models\Room;
use App\Services\RoomManagementRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RoomTypeController extends Controller
{
    public const MAX_IMAGES_PER_TYPE = 5;

    public function index(): JsonResponse
    {
        $roomTypes = RoomType::with('images')
            ->withCount('rooms')
            ->orderBy('base_price')
            ->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Lấy danh sách hạng phòng thành công.',
            'data'    => $roomTypes,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $roomType = RoomType::with('images')->withCount('rooms')->find($id);

        if (!$roomType) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy hạng phòng.',
            ], 404);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Chi tiết hạng phòng.',
            'data'    => $roomType,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'        => ['required', 'string', 'max:100', 'unique:room_types,name'],
            'base_price'  => ['required', 'numeric', 'min:0'],
            'max_guests'  => ['required', 'integer', 'min:1', 'max:20'],
            'bed_count'   => ['nullable', 'integer', 'min:1', 'max:10'],
            'bed_type'    => ['nullable', 'string', 'max:50'],
            'area_sqm'    => ['nullable', 'numeric', 'min:1', 'max:500'],
            'amenities'   => ['nullable', 'array'],
            'amenities.*' => ['string', 'max:50'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $roomType = RoomType::create([
            'name'        => trim($validated['name']),
            'base_price'  => $validated['base_price'],
            'max_guests'  => $validated['max_guests'],
            'bed_count'   => $validated['bed_count'] ?? 1,
            'bed_type'    => $validated['bed_type'] ?? 'King',
            'area_sqm'    => $validated['area_sqm'] ?? null,
            'amenities'   => array_values(array_unique($validated['amenities'] ?? [])),
            'description' => $validated['description'] ?? null,
        ]);

        $roomType->load('images')->loadCount('rooms');

        return response()->json([
            'status'  => 'success',
            'message' => 'Tạo hạng phòng thành công.',
            'data'    => $roomType,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $roomType = RoomType::find($id);
        if (!$roomType) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy hạng phòng.',
            ], 404);
        }

        $validated = $request->validate([
            'name'             => ['sometimes', 'required', 'string', 'max:100', 'unique:room_types,name,' . $id],
            'base_price'       => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'max_guests'       => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'bed_count'        => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'bed_type'         => ['sometimes', 'required', 'string', 'max:50'],
            'area_sqm'         => ['nullable', 'numeric', 'min:1', 'max:500'],
            'amenities'        => ['nullable', 'array'],
            'amenities.*'      => ['string', 'max:50'],
            'description'      => ['nullable', 'string', 'max:2000'],
            'sync_room_prices' => ['nullable', 'boolean'],
        ]);

        $syncRoomPrices = (bool) ($validated['sync_room_prices'] ?? false);
        unset($validated['sync_room_prices']);

        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim($validated['name']);
        }
        if (array_key_exists('amenities', $validated)) {
            $validated['amenities'] = array_values(array_unique($validated['amenities'] ?? []));
        }

        DB::transaction(function () use ($roomType, $validated, $syncRoomPrices): void {
            $roomType = RoomType::lockForUpdate()->findOrFail($roomType->id);
            $rooms = Room::where('room_type_id', $roomType->id)->orderBy('id')->lockForUpdate()->get();
            $rules = app(RoomManagementRules::class);
            if ($syncRoomPrices && array_key_exists('base_price', $validated)) {
                foreach ($rooms as $room) {
                    if ((float) $room->price_per_night !== (float) $validated['base_price']) {
                        $rules->assertAllowed($room, $rules->priceReasons($room), 'Đổi giá theo hạng');
                    }
                }
            }
            $oldName = $roomType->name;
            $roomType->update($validated);

            foreach ($rooms as $room) {
                if (array_key_exists('name', $validated) && $validated['name'] !== $oldName) $room->room_type = $roomType->name;
                if ($syncRoomPrices && array_key_exists('base_price', $validated)) $room->price_per_night = $roomType->base_price;
                $room->save();
            }
        });

        $roomType->refresh();
        $roomType->load('images')->loadCount('rooms');

        return response()->json([
            'status'  => 'success',
            'message' => 'Cập nhật hạng phòng thành công.',
            'data'    => $roomType,
        ]);
    }

    public function uploadImages(Request $request, int $id): JsonResponse
    {
        $roomType = RoomType::find($id);
        if (!$roomType) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy hạng phòng.',
            ], 404);
        }

        if ($request->hasFile('image') && !$request->hasFile('images')) {
            $request->merge(['images' => [$request->file('image')]]);
        }

        $validated = $request->validate([
            'images'   => ['required', 'array', 'min:1', 'max:' . self::MAX_IMAGES_PER_TYPE],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'alt_text' => ['nullable', 'string', 'max:255'],
        ]);

        $files = $validated['images'];
        $existingCount = $roomType->images()->count();
        if ($existingCount + count($files) > self::MAX_IMAGES_PER_TYPE) {
            return response()->json([
                'status'  => 'error',
                'message' => "Mỗi hạng phòng chỉ được tải lên tối đa " . self::MAX_IMAGES_PER_TYPE . " ảnh (hiện có {$existingCount}/" . self::MAX_IMAGES_PER_TYPE . " ảnh).",
            ], 422);
        }

        $hasPrimary = $roomType->images()->where('is_primary', true)->exists();
        $nextOrder = (int) ($roomType->images()->max('sort_order') ?? -1) + 1;
        $altText = trim((string) ($validated['alt_text'] ?? ''));

        foreach ($files as $index => $file) {
            $path = $file->store("room-types/{$roomType->id}", 'public');
            $isPrimary = !$hasPrimary && $index === 0;

            RoomTypeImage::create([
                'room_type_id' => $roomType->id,
                'path'         => $path,
                'alt_text'     => $altText !== '' ? $altText : $roomType->name,
                'sort_order'   => $nextOrder + $index,
                'is_primary'   => $isPrimary,
            ]);
        }

        $roomType->load('images')->loadCount('rooms');

        return response()->json([
            'status'  => 'success',
            'message' => 'Tải ảnh hạng phòng thành công.',
            'data'    => $roomType,
        ], 201);
    }

    public function setPrimaryImage(int $id, int $imageId): JsonResponse
    {
        $roomType = RoomType::find($id);
        $image = $roomType ? $roomType->images()->where('id', $imageId)->first() : null;

        if (!$roomType || !$image) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy ảnh hạng phòng.',
            ], 404);
        }

        DB::transaction(function () use ($roomType, $image): void {
            $roomType->images()->update(['is_primary' => false]);
            $image->update(['is_primary' => true]);
        });

        $roomType->load('images')->loadCount('rooms');

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã đặt ảnh đại diện cho hạng phòng.',
            'data'    => $roomType,
        ]);
    }

    public function deleteImage(int $id, int $imageId): JsonResponse
    {
        $roomType = RoomType::find($id);
        $image = $roomType ? $roomType->images()->where('id', $imageId)->first() : null;

        if (!$roomType || !$image) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Không tìm thấy ảnh hạng phòng.',
            ], 404);
        }

        $wasPrimary = $image->is_primary;
        if ($image->path && Storage::disk('public')->exists($image->path)) {
            Storage::disk('public')->delete($image->path);
        }
        $image->delete();

        if ($wasPrimary) {
            $next = $roomType->images()->orderBy('sort_order')->orderBy('id')->first();
            if ($next) {
                $next->update(['is_primary' => true]);
            }
        }

        $roomType->load('images')->loadCount('rooms');

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã xóa ảnh hạng phòng.',
            'data'    => $roomType,
        ]);
    }

    public function serveImageFile(int $id, int $imageId): StreamedResponse
    {
        $image = RoomTypeImage::where('room_type_id', $id)->find($imageId);

        if (!$image || !$image->path || !Storage::disk('public')->exists($image->path)) {
            abort(404, 'Không tìm thấy ảnh hạng phòng.');
        }

        return Storage::disk('public')->response($image->path, null, [
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }
}
