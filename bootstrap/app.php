<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Tüm yanıtlara güvenlik başlıkları ekle (clickjacking / MIME-sniffing / referrer)
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Abonelik kapısı — 'subscription' alias'ı (premium orchestrator uçlarında kullanılır).
        // Adminler ve aktif aboneler geçer; ücretsiz kullanıcılar otonom ajan çalıştıramaz.
        $middleware->alias([
            'subscription' => \App\Http\Middleware\EnsureActiveSubscription::class,
        ]);

        // İstem işi bayrağı (docs/ISTEM-ISI.md): hız sınırlarından ÖNCE çalışır. Laravel öncelik listesi throttle'ı
        // öne alır; bayrak kapalıyken anahtar kovası sorgusu hiç koşmasın (Astra, 3. tur).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\IstemIsleriAcik::class,
        );

        $middleware->validateCsrfTokens(except: [
            'api/admin/*',
        ]);
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                abort(401, 'Unauthenticated.');
            }
            return '/admin/login';
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
