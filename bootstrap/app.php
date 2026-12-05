<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role'       => \Spatie\Permission\Middleware\RoleMiddleware::class,
            // تفويض الـ API: قدرة الرمز وصلاحية الدور معاً، لا أحدهما
            'api.can'    => \App\Http\Middleware\EnsureApiPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // التنبيه بجوار السجل لا بدلاً منه (OBS-02): الدالة لا تُرجع false
        // فيبقى التسجيل الافتراضي كما هو — الملفّ المحلي هو الأثر الكامل،
        // والتنبيه إشارةٌ إليه.
        $exceptions->report(function (\Throwable $e): void {
            \App\Support\ErrorAlert::record($e);
        });

        // طلبات Livewire تُعرض استجابتها داخل مودال خطأ في الواجهة. بلا
        // هذا يرى المستخدم صفحة 429 الافتراضية بالإنجليزية محشورةً في
        // المودال؛ معها يرى سبباً مفهوماً وما يفعله.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->hasHeader('X-Livewire')) {
                return null;
            }

            $seconds = $e->getHeaders()['Retry-After'] ?? 60;

            return response(
                "طلبات كثيرة في وقت قصير. انتظر {$seconds} ثانية ثم أعد المحاولة.",
                429,
                $e->getHeaders()
            );
        });
    })->create();
