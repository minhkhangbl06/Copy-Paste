<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SiteSettingController extends Controller
{
    private const HERO_KEY = 'hero_image';
    private const DEFAULT_ALT = 'Không gian nghỉ ngơi tại Copy Paste Hotel';

    public function showHeroImage(): JsonResponse
    {
        $setting = SiteSetting::where('key', self::HERO_KEY)->first();

        return response()->json([
            'status'  => 'success',
            'message' => 'Lấy cấu hình ảnh trang chủ thành công.',
            'data'    => $this->formatHeroPayload($setting),
        ]);
    }

    public function serveHeroImageFile(): StreamedResponse
    {
        $setting = SiteSetting::where('key', self::HERO_KEY)->first();
        $path = $setting?->value;

        if (!$path || !Storage::disk('public')->exists($path)) {
            abort(404, 'Không tìm thấy ảnh trang chủ đã cấu hình.');
        }

        return Storage::disk('public')->response($path, null, [
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    public function updateHeroImage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image'    => ['required_without:alt_text', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'alt_text' => ['nullable', 'string', 'max:255'],
        ]);

        $setting = SiteSetting::firstOrNew(['key' => self::HERO_KEY]);

        if ($request->hasFile('image')) {
            $oldPath = $setting->value;
            $newPath = $request->file('image')->store('hero', 'public');
            $setting->value = $newPath;

            if ($oldPath && $oldPath !== $newPath && Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        $meta = $setting->meta ?? [];
        if ($request->has('alt_text')) {
            $alt = trim((string) ($validated['alt_text'] ?? ''));
            $meta['alt_text'] = $alt !== '' ? $alt : self::DEFAULT_ALT;
        }
        $setting->meta = $meta;
        $setting->save();

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã cập nhật ảnh giới thiệu trang chủ.',
            'data'    => $this->formatHeroPayload($setting),
        ]);
    }

    public function resetHeroImage(): JsonResponse
    {
        $setting = SiteSetting::where('key', self::HERO_KEY)->first();

        if ($setting) {
            if ($setting->value && Storage::disk('public')->exists($setting->value)) {
                Storage::disk('public')->delete($setting->value);
            }
            $setting->delete();
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Đã khôi phục ảnh mặc định cho trang chủ.',
            'data'    => $this->formatHeroPayload(null),
        ]);
    }

    /**
     * @return array{image_url: ?string, alt_text: string, is_custom: bool}
     */
    private function formatHeroPayload(?SiteSetting $setting): array
    {
        $hasCustomImage = $setting !== null
            && !empty($setting->value)
            && Storage::disk('public')->exists($setting->value);

        $altText = trim((string) ($setting?->meta['alt_text'] ?? ''));

        return [
            'image_url' => $hasCustomImage
                ? url('/api/settings/hero-image/file') . '?v=' . ($setting->updated_at?->getTimestamp() ?? time())
                : null,
            'alt_text'  => $altText !== '' ? $altText : self::DEFAULT_ALT,
            'is_custom' => $hasCustomImage,
        ];
    }
}
