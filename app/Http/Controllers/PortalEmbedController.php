<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\PortalErisimi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Embeddable client portal page. External websites (listed in allowed_origins) can embed this
 * adresi iframe ile açar; sayfa portalın kendisidir, gömülü kipte (menü ve alt bilgi yok). Çerçeve izni yalnız portalın
 * izinli kökenlerine verilir (CSP frame-ancestors); izinli kökeni olmayan, pasif ya da bulunmayan portal çerçevede açılmaz.
 * Köken listesi kimlik doğrulaması değildir: bağlantıyı bilen portal API'sine yine erişir (portal bağlantısı gibi).
 * Anahtar portalın kendisi (ppk_) ya da kişiye üretilmiş kısa erişim (pak_) olabilir; çözüm App\Services\PortalErisimi.
 */
class PortalEmbedController
{
    public function __invoke(string $clientKey, string $portalToken): Response
    {
        $project = Project::where('client_key', $clientKey)->first();
        $portal = $project !== null ? (PortalErisimi::coz($project, $portalToken)[0] ?? null) : null;
        $kokenler = $portal?->izinliKokenler() ?? [];
        $cerceve = $kokenler === [] ? "frame-ancestors 'none'" : 'frame-ancestors ' . implode(' ', $kokenler);

        return response()->view('app', [], $kokenler === [] ? 404 : 200)->withHeaders([
            'Content-Security-Policy' => $cerceve,
            // Gizli bağlantı: önbelleğe alınmaz, yönlendiren adresle sızmaz, arama motoruna girmez.
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
