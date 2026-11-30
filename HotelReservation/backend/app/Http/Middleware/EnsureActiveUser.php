<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum') ?? $request->user();

        if (!$user) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Chưa xác thực: Vui lòng đăng nhập để tiếp tục truy cập tài nguyên này.',
            ], 401);
        }

        $current = ($user instanceof \Illuminate\Database\Eloquent\Model && $user->exists)
            ? ($user->fresh() ?? $user)
            : $user;

        $request->setUserResolver(fn () => $current);

        if (method_exists($current, 'isActive') && !$current->isActive()) {
            if (method_exists($current, 'tokens')) {
                $current->tokens()->delete();
            }

            return response()->json([
                'status'  => 'error',
                'message' => 'Tài khoản của bạn đã bị khóa hoặc ngừng hoạt động.',
            ], 403);
        }

        return $next($request);
    }
}
