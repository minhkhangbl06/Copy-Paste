<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomType;
use App\Services\RoomManagementRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffRoomController extends Controller
{
    public function __construct(private RoomManagementRules $rules) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'room_type_id' => ['nullable', 'integer', 'exists:room_types,id'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $rooms = Room::with('roomType.images')->orderBy('room_number')
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where('room_number', 'like', '%' . trim($v) . '%'))
            ->when($filters['room_type_id'] ?? null, fn ($q, $v) => $q->where('room_type_id', $v))
            ->when(isset($filters['is_active']), fn ($q) => $q->where('is_active', $filters['is_active']))->get();
        return response()->json(['status' => 'success', 'data' => $rooms->map(fn ($room) => $this->serialize($room))]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $room = $this->uniqueRoom(function () use ($data) {
            return DB::transaction(function () use ($data) {
                $type = RoomType::lockForUpdate()->findOrFail($data['room_type_id']);
                return Room::create($data + ['room_type' => $type->name, 'status' => 'available', 'is_active' => true]);
            });
        });
        return response()->json(['status' => 'success', 'message' => 'Đã tạo phòng.', 'data' => $this->serialize($room)], 201);
    }

    public function update(Request $request, int $id)
    {
        $reference = Room::find($id) ?? abort(404, 'Không tìm thấy phòng.');
        $data = $this->validateData($request, $id);
        $room = $this->uniqueRoom(function () use ($data, $reference, $id) {
            return DB::transaction(function () use ($data, $reference, $id) {
                // Membership changes and sync use type -> rooms ascending; booking creation locks rooms ascending.
                $typeId = $data['room_type_id'] ?? $reference->room_type_id;
                $type = $typeId ? RoomType::lockForUpdate()->findOrFail($typeId) : null;
                $room = Room::lockForUpdate()->find($id) ?? abort(404, 'Không tìm thấy phòng.');
                abort_if(!isset($data['room_type_id']) && $room->room_type_id !== $reference->room_type_id, 409, 'Hạng phòng đã thay đổi; vui lòng tải lại.');
                $caps = $this->rules->capabilities($room);
                if ((isset($data['room_number']) && $data['room_number'] !== $room->room_number)
                    || (isset($data['room_type_id']) && (int) $data['room_type_id'] !== (int) $room->room_type_id)) {
                    $this->rules->assertAllowed($room, $caps['reasons']['identity'], 'Đổi số phòng/hạng');
                }
                if (isset($data['floor']) && (int) $data['floor'] !== $room->floor) $this->rules->assertAllowed($room, $caps['reasons']['floor'], 'Sửa tầng');
                if (isset($data['price_per_night']) && (float) $data['price_per_night'] !== (float) $room->price_per_night) {
                    $this->rules->assertAllowed($room, $caps['reasons']['price'], 'Đổi giá');
                }
                if (isset($data['is_active']) && !$data['is_active'] && $room->is_active) $this->rules->assertAllowed($room, $caps['reasons']['deactivate'], 'Ngừng hoạt động');
                if (isset($data['room_type_id'])) $data['room_type'] = $type->name;
                $room->update($data);
                return $room;
            });
        });
        return response()->json(['status' => 'success', 'message' => 'Đã cập nhật phòng.', 'data' => $this->serialize($room)]);
    }

    public function destroy(int $id)
    {
        $reference = Room::find($id) ?? abort(404, 'Không tìm thấy phòng.');
        try {
            DB::transaction(function () use ($reference, $id) {
                if ($reference->room_type_id) RoomType::lockForUpdate()->findOrFail($reference->room_type_id);
                $room = Room::lockForUpdate()->find($id) ?? abort(404, 'Không tìm thấy phòng.');
                abort_if($room->room_type_id !== $reference->room_type_id, 409, 'Hạng phòng đã thay đổi; vui lòng tải lại.');
                // Re-read every source only after acquiring the same Room lock as booking creation.
                $this->rules->assertAllowed($room, $this->rules->deleteReasons($room), 'Xóa');
                $room->delete();
            });
        } catch (QueryException $e) {
            // FK checks serialize concurrent new references with this delete; roll back on conflict.
            if (!in_array((string) $e->getCode(), ['23000', '23503', '40001', '40P01'])
                && !in_array((int) ($e->errorInfo[1] ?? 0), [19, 1205, 1213, 547])) throw $e;
            abort(409, "Phòng {$reference->room_number} — Xóa: dữ liệu phòng vừa thay đổi hoặc đang được sử dụng; vui lòng tải lại.");
        }
        return response()->json(['status' => 'success', 'message' => "Đã xóa phòng {$reference->room_number}."]);
    }

    private function validateData(Request $request, ?int $id = null): array
    {
        $allowed = ['room_number', 'room_type_id', 'floor', 'price_per_night'];
        if ($id !== null) $allowed[] = 'is_active';
        $unknown = array_diff(array_keys($request->all()), $allowed);
        if ($unknown) throw ValidationException::withMessages(array_fill_keys($unknown, 'Trường không được phép quản lý tại đây.'));
        if (is_string($request->input('room_number'))) $request->merge(['room_number' => trim($request->input('room_number'))]);
        $presence = $id === null ? 'required' : 'sometimes';
        return $request->validate([
            'room_number' => [$presence, 'required', 'string', 'max:255', Rule::unique('rooms')->ignore($id)],
            'room_type_id' => [$presence, 'required', 'integer', 'exists:room_types,id'],
            'floor' => [$presence, 'required', 'integer', 'min:0', 'max:2147483647'],
            'price_per_night' => [$presence, 'required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);
    }

    private function uniqueRoom(callable $action): Room
    {
        try { return $action(); }
        catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(['room_number' => 'Số phòng đã tồn tại, kể cả phòng ngừng hoạt động.']);
        }
    }

    private function serialize(Room $room): array
    {
        return $room->load('roomType.images')->toArray() + ['capabilities' => $this->rules->capabilities($room)];
    }
}
