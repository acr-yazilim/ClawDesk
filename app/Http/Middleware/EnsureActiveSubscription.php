<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (!$user->hasActiveSubscription()) {
            return response()->json([
                'message' => 'Aktif abonelik gerekli. Lütfen bir plan satın alın.',
                'requires_subscription' => true,
            ], 403);
        }

        return $next($request);
    }
}
