<?php

namespace App\Console\Commands;

use App\Models\ClientPortalAccess;
use Illuminate\Console\Command;

/**
 * Eski kısa portal erişimlerini siler (docs/PORTAL-WIDGET.md "Kısa erişim") — her gece, TEK düğümde. Merkez her çerçeve
 * açılışında yeni erişim üretir; süresi ya da kapanışı 7 günden eski kayıtlar silinir. Talebi kimin yazdığı talebin kendisinde
 * (todos.portal_person_ref) kaldığı için silme denetim kaydını bozmaz. Kapatılan kişi kimlikleri (iptal kayıtları) silinmez.
 */
class PortalErisimTemizle extends Command
{
    protected $signature = 'portal:erisim-temizle';

    protected $description = 'Süresi ya da kapanışı 7 günden eski kısa portal erişimlerini siler.';

    public function handle(): int
    {
        $sinir = now()->subDays(7);
        $silinen = ClientPortalAccess::query()
            ->where(fn ($q) => $q->where('expires_at', '<', $sinir)->orWhere('revoked_at', '<', $sinir))
            ->delete();
        $this->info('Silinen kısa erişim: '.$silinen);

        return self::SUCCESS;
    }
}
