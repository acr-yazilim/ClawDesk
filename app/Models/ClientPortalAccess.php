<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Portala kişiye bağlı kısa erişim (docs/PORTAL-WIDGET.md "Kısa erişim"). create_portal_access üretir, revoke_portal_access
 * kapatır; çözüm App\Services\PortalErisimi. Anahtar (pak_ + 40 hex) bir kez döner; yalnız özeti saklanır. person_ref
 * çağıran sistemin opak kimliğidir: ad ya da e-posta taşımaz.
 */
class ClientPortalAccess extends Model
{
    public const ONEK = 'pak_';

    protected $fillable = ['portal_id', 'token_hash', 'person_ref', 'ai_key_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];

    protected $hidden = ['token_hash'];

    public static function ozet(string $belirtec): string
    {
        return hash('sha256', $belirtec);
    }

    /** Süresi dolmamış ve kapatılmamış erişimler. */
    public function scopeEtkin(Builder $sorgu): Builder
    {
        return $sorgu->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function portal()
    {
        return $this->belongsTo(ClientPortal::class, 'portal_id');
    }
}
