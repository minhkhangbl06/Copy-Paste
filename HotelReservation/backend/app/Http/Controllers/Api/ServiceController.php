<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class ServiceController extends Controller
{
    /**
     * Lấy danh sách dịch vụ (khách hoặc nhân viên xem).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Service::query();

        // Lọc theo danh mục nếu có: food, laundry, spa, minibar,...
        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }

        // Tìm kiếm theo tên
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->query('search') . '%');
        }

        // Mặc định chỉ lấy dịch vụ đang mở phục vụ (is_available = true)
        if ($request->boolean('all') !== true) {
            $query->where('is_available', true);
        }

        $services = $query->orderBy('category')->orderBy('name')->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Lấy danh sách dịch vụ thành công.',
            'data' => $services,
        ]);
    }

    /**
     * Xem chi tiết 1 dịch vụ.
     */
    public function show(int $id): JsonResponse
    {
        $service = Service::find($id);

        if (!$service) {
            return response()->json([
                'status' => 'error',
                'message' => 'Không tìm thấy dịch vụ.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Chi tiết dịch vụ.',
            'data' => $service,
        ]);
    }

    /**
     * Thêm mới dịch vụ vào menu/danh mục (Dành cho Admin/Manager).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateData($request);

        $service = Service::create($validated)->refresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Thêm dịch vụ thành công.',
            'data' => $service,
        ], 201);
    }
    public function managedIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255', 'category' => 'nullable|string|max:100',
            'is_available' => 'sometimes|boolean',
        ], ['string' => 'Bộ lọc không hợp lệ.', 'max' => 'Bộ lọc quá dài.', 'boolean' => 'Tình trạng không hợp lệ.']);
        $services = Service::query()
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . trim($filters['search']) . '%'))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $filters['category']))
            ->when(isset($filters['is_available']), fn ($q) => $q->where('is_available', $filters['is_available']))
            ->withExists('orderItems')->orderBy('category')->orderBy('name')->get();
        return response()->json(['status' => 'success', 'data' => $services->map(fn ($s) => $this->serialize($s)),
            'categories' => Service::whereNotNull('category')->distinct()->orderBy('category')->pluck('category')]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $this->validateData($request, true);
        $service = DB::transaction(function () use ($data, $id) {
            $service = Service::lockForUpdate()->find($id) ?? abort(404, 'Không tìm thấy dịch vụ.');
            // The same Service lock serializes identity changes with order item creation.
            $used = $service->orderItems()->exists();
            $identityChanged = (isset($data['name']) && $data['name'] !== $service->name)
                || (isset($data['unit']) && $data['unit'] !== $service->unit);
            abort_if($used && $identityChanged, 409, 'Tên và đơn vị đã được sử dụng. Hãy ngừng dịch vụ cũ và tạo dịch vụ mới.');
            $service->update($data);
            return $service;
        });
        return response()->json(['status' => 'success', 'message' => 'Đã cập nhật dịch vụ.', 'data' => $this->serialize($service)]);
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {
                $service = Service::lockForUpdate()->find($id) ?? abort(404, 'Không tìm thấy dịch vụ.');
                abort_if($service->orderItems()->exists(), 409, 'Không thể xóa dịch vụ đã được sử dụng. Hãy ngừng phục vụ.');
                $service->delete();
            });
        } catch (QueryException $e) {
            $driver = (int) ($e->errorInfo[1] ?? 0);
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            // Only recognized FK violations; unrelated database errors must remain visible.
            $fk = $state === '23503' || in_array($driver, [1451, 1452, 787], true)
                || ($driver === 547 && preg_match('/foreign key|reference constraint/i', $e->getMessage()))
                || ($driver === 19 && str_contains(strtolower($e->getMessage()), 'foreign key'));
            if (!$fk) throw $e;
            abort(409, 'Dịch vụ đang được sử dụng. Vui lòng tải lại danh sách.');
        }
        return response()->json(['status' => 'success', 'message' => 'Đã xóa dịch vụ.']);
    }

    private function validateData(Request $request, bool $updating = false): array
    {
        foreach (['name', 'unit', 'category'] as $field) {
            if (is_string($request->input($field))) $request->merge([$field => trim($request->input($field))]);
        }
        $presence = $updating ? 'sometimes' : 'required';
        return $request->validate([
            'name' => [$presence, 'required', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'price' => [$presence, 'required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'unit' => ['sometimes', 'required', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_available' => ['sometimes', 'required', 'boolean'],
        ], [
            'required' => ':attribute không được để trống.', 'string' => ':attribute phải là văn bản.',
            'max' => ':attribute vượt giới hạn cho phép.', 'numeric' => 'Giá phải là số.',
            'min' => 'Giá không được âm.', 'decimal' => 'Giá chỉ có tối đa 2 chữ số thập phân.',
            'boolean' => 'Tình trạng không hợp lệ.',
        ], ['name' => 'Tên dịch vụ', 'unit' => 'Đơn vị', 'category' => 'Nhóm', 'description' => 'Mô tả', 'price' => 'Giá']);
    }

    private function serialize(Service $service): array
    {
        $used = $service->order_items_exists ?? $service->orderItems()->exists();
        $data = $service->toArray();
        unset($data['order_items_exists']);
        return $data + ['capabilities' => [
            'can_change_identity' => !$used, 'can_delete' => !$used,
            'identity_reason' => $used ? 'Tên và đơn vị đã được sử dụng. Muốn đổi, hãy ngừng dịch vụ cũ và tạo mới.' : '',
            'delete_reason' => $used ? 'Không thể xóa dịch vụ đã được sử dụng.' : '',
        ]];
    }

}
