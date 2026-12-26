<?php

namespace App\Http\Middleware;

use App\Models\AiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * MCP ucunun kimliği: "Authorization: Bearer dak_…" (App\Models\AiKey). Bayrak kapalı → 404. Geçersiz / iptal / süresi
 * dolmuş anahtar → 401 + WWW-Authenticate (MCP istemcileri bunu okur). Kapalı kullanıcı → 403. Anahtar başına dakika
 * sınırı → 429. Geçerse istek anahtarın sahibi adına koşar (Auth::setUser) ve anahtar isteğe eklenir ('ai_key').
 */
class AuthenticateAiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('mcp_ai.enabled'), 404);

        $token = (string) $request->bearerToken();
        $key = $token !== '' ? AiKey::findActive($token) : null;
        if (! $key) {
            return response()->json(['error' => 'invalid_token', 'message' => 'Geçersiz, iptal edilmiş ya da süresi dolmuş yapay zekâ anahtarı.'], 401)
                ->header('WWW-Authenticate', 'Bearer realm="acr-claw-mcp", error="invalid_token"');
        }
        if (! $key->user || ! $key->user->is_active) {
            return response()->json(['error' => 'forbidden', 'message' => 'Account is inactive.'], 403);
        }
        $limit = max(1, (int) config('mcp_ai.rate_per_minute', 60));
        if (! RateLimiter::attempt('mcp-ai:'.$key->id, $limit, fn () => true, 60)) {
            return response()->json(['error' => 'rate_limited', 'message' => 'Dakikalık istek sınırı aşıldı.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn('mcp-ai:'.$key->id));
        }

        Auth::setUser($key->user);
        $request->attributes->set('ai_key', $key);
        $key->touchUsage();

        return $next($request);
    }
}
