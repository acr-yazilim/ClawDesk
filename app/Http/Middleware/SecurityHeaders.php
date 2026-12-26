<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Tüm yanıtlara temel güvenlik başlıklarını ekler.
     * (clickjacking, MIME-sniffing, referrer sızıntısı, eski tarayıcı XSS).
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $headers = [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-XSS-Protection' => '0',
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        ];

        // Yanıt kendi çerçeve kuralını (CSP frame-ancestors) taşıyorsa X-Frame-Options yazılmaz: SAMEORIGIN, gömülebilir
        // portalın izinli kökenlerini de engellerdi (PortalEmbedController). Öteki bütün yanıtlarda SAMEORIGIN sürer.
        if (str_contains((string) $response->headers->get('Content-Security-Policy'), 'frame-ancestors')) {
            unset($headers['X-Frame-Options']);
        }

        foreach ($headers as $key => $value) {
            if (!$response->headers->has($key)) {
                $response->headers->set($key, $value);
            }
        }

        // İndirilen dosyaların tarayıcıda çalıştırılmasını engelle (stored-XSS savunması)
        if ($request->is('storage/*') || $request->is('api/downloads/*')) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        }

        return $response;
    }
}
