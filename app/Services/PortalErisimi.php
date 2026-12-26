<?php

namespace App\Services;

use App\Models\ClientPortal;
use App\Models\ClientPortalAccess;
use App\Models\Project;

/**
 * Portal anahtarının çözümü — TEK YER (docs/PORTAL-WIDGET.md). Gömme sayfası ve portal API'si portalı yalnız buradan bulur.
 *
 * - ppk_…: portalın kendi uzun ömürlü anahtarı (portal bağlantısı, gizli sayfa).
 * - pak_…: bir kişiye üretilmiş kısa erişim (create_portal_access). Süresi dolmamış, kapatılmamış olmalı ve portalı açık olmalı.
 *   Kısa erişim yalnız talep listesi, talep yazma ve karar cevabı içindir; Telegram bağlama gibi portal düzeyi işler onu
 *   kabul etmez ($kisaErisimOlur = false).
 * Bulunmayan anahtar, kapalı portal, süresi dolmuş ya da kapatılmış erişim aynı sonucu verir (null → çağıran 404).
 */
final class PortalErisimi
{
    /** @return array{0: ClientPortal, 1: ?ClientPortalAccess}|null */
    public static function coz(Project $project, string $belirtec, bool $kisaErisimOlur = true): ?array
    {
        if (! str_starts_with($belirtec, ClientPortalAccess::ONEK)) {
            $portal = $project->portals()->where('token', $belirtec)->where('is_active', true)->first();

            return $portal !== null ? [$portal, null] : null;
        }
        if (! $kisaErisimOlur) {
            return null;
        }
        $erisim = ClientPortalAccess::query()->etkin()->where('token_hash', ClientPortalAccess::ozet($belirtec))->with('portal')->first();
        $portal = $erisim?->portal;
        if ($portal === null || ! $portal->is_active || (int) $portal->project_id !== (int) $project->id) {
            return null;
        }
        // Son kullanım en çok beş dakikada bir yazılır: her istekte veritabanına yazım olmaz.
        if ($erisim->last_used_at === null || $erisim->last_used_at->lt(now()->subMinutes(5))) {
            $erisim->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return [$portal, $erisim];
    }

    /** Proje ve anahtar; bulunamazsa 404 (portal API'sinin uçları). @return array{0: Project, 1: ClientPortal, 2: ?ClientPortalAccess} */
    public static function cozVeyaBulunamadi(string $clientKey, string $belirtec, bool $kisaErisimOlur = true): array
    {
        $project = Project::where('client_key', $clientKey)->firstOrFail();
        $sonuc = self::coz($project, $belirtec, $kisaErisimOlur);
        abort_if($sonuc === null, 404);

        return [$project, $sonuc[0], $sonuc[1]];
    }
}
