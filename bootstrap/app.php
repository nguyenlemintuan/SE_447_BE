<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            "adminMiddle"    => \App\Http\Middleware\AdminMiddleware::class,
            "customerMiddle"     => \App\Http\Middleware\CustomerMiddleware::class
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Gọi API quá giới hạn (throttle): trả thông báo tiếng Việt thay cho "Too Many Attempts."
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                $message = 'Bạn thao tác hơi nhanh, vui lòng đợi khoảng 1 phút rồi thử lại.';

                return response()->json(['status' => false, 'message' => $message, 'error' => $message], 429, $e->getHeaders());
            }
        });
    })->create();
