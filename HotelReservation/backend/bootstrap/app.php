<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => \App\Http\Middleware\EnsureActiveUser::class,
            'role'   => \App\Http\Middleware\RequireRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, \Throwable $error) =>
                $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Chưa xác thực: Vui lòng đăng nhập để tiếp tục truy cập tài nguyên này.',
                ], 401);
            }
        });

        $renderForbidden = function (Request $request, string $message) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $message ?: 'Truy cập bị từ chối: Bạn không có quyền thực hiện thao tác này.',
                ], 403);
            }
        };

        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) =>
            $renderForbidden($request, $e->getMessage())
        );

        $exceptions->render(fn (AuthorizationException $e, Request $request) =>
            $renderForbidden($request, $e->getMessage())
        );
    })->create();
