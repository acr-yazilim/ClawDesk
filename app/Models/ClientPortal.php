<?php
namespace App\Models;

use App\Models\Concerns\HasTelegramLinkCode;
use Illuminate\Database\Eloquent\Model;

class ClientPortal extends Model
{
    use HasTelegramLinkCode;

    // telegram_chat_id toplu atamaya KAPALI: yalnız kod akışıyla (bindChat) yazılır.
    // human_approval: bu portalın talepleri approver ajanına HİÇ gitmez, yalnız
    // panelden onaylanır (26.09.2026 — otomatik kaynaklı portallar için).
    // Gömülebilir portal (26.10.2026, docs/PORTAL-WIDGET.md): allowed_origins, show_comments, created_via, external_ref.
    // notify_owner (27.10.2026): false ise yeni talep ve verilen karar sahibine bildirilmez (merkezin deneme portalı).
    // estimate_required (28.10.2026, docs/IS-SURESI.md bölüm 6): paket portalı — iş önce salt-okur tahmin turundan geçer.
    // auto_approve (15.11.2026): açıksa bu portalın talebi onaylı doğar (PortalRequests). Yalnız sahibi panelden açar;
    // human_approval ile birlikte açık olamaz (AdminApiController::updatePortal) ve proje insan onayı kipindeyse yok sayılır.
    protected $fillable = ['project_id', 'name', 'token', 'is_active', 'human_approval', 'auto_approve', 'allowed_origins', 'show_comments', 'created_via', 'external_ref', 'notify_owner', 'estimate_required'];
    protected $casts = ['is_active' => 'boolean', 'human_approval' => 'boolean', 'auto_approve' => 'boolean', 'link_code_expires_at' => 'datetime',
        'allowed_origins' => 'array', 'show_comments' => 'boolean', 'notify_owner' => 'boolean', 'estimate_required' => 'boolean'];

    /** Gömme sayfasını çerçeveye alabilecek köken: https ve yalnız şema + ana bilgisayar (+ kapı); yerel geliştirmede http. */
    public const KOKEN_DESENI = '#^(https://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d{1,5})?|http://(localhost|127\.0\.0\.1)(:\d{1,5})?)$#';

    public static function kokenGecerliMi(mixed $koken): bool
    {
        return is_string($koken) && preg_match(self::KOKEN_DESENI, $koken) === 1;
    }

    /** Geçerli izinli kökenler (kayıttaki bozuk değer sayılmaz). Boş liste: portal gömülemez. @return list<string> */
    public function izinliKokenler(): array
    {
        return array_values(array_unique(array_filter((array) $this->allowed_origins, [self::class, 'kokenGecerliMi'])));
    }
    // Sohbet kimliği ve bağlama kodu yanıtlarda dönmez; yalnız "bağlı mı" döner.
    protected $hidden = ['telegram_chat_id', 'telegram_user_id', 'link_code', 'link_code_expires_at'];
    protected $appends = ['telegram_linked'];

    public static function linkCodePrefix(): string
    {
        return 'plk';
    }

    protected static function boot() {
        parent::boot();
        static::creating(function ($portal) {
            if (empty($portal->token)) {
                $portal->token = 'ppk_' . bin2hex(random_bytes(16));
            }
        });
        // Portal silinince işlerinin portal_id'si NULL olur (nullOnDelete) ve onay kapısı portal_id NULL işi
        // "güvenilir kaynak" sayar: onaysız müşteri talebi runner'a açılırdı (26.10.2026, portal widget işi).
        // Silmeden önce bu portalın onaysız ve bitmemiş talepleri kapatılır; panel ve dev API aynı yoldan geçer.
        // Eloquent örneğiyle kaydedilir (toplu update değil): bitiş damgası ve zamanlı görev kuralları da çalışır.
        static::deleting(function (ClientPortal $portal) {
            $portal->todos()->where('approved', false)->whereNotIn('status', Todo::FINISHED_STATUSES)->get()
                ->each(function (Todo $todo) {
                    $todo->status = 'closed';
                    $todo->save();
                    $todo->comments()->create(['body' => 'Portal silindi; onaylanmamış bu talep kapatıldı.', 'author' => 'system']);
                });
        });
    }

    /**
     * Silme kilitli işlemde: önce portal satırı kilitlenir, sonra onaysız talepler kapatılır (deleting) ve satır silinir.
     * Talep açma (PortalRequests::create) aynı satırı kilitler: silme taramasından sonra açılıp portalsız (portal_id NULL
     * = "güvenilir") kalan talep olamaz (Astra, 04.11.2026).
     */
    public function delete()
    {
        return \Illuminate\Support\Facades\DB::transaction(function () {
            static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            return parent::delete();
        });
    }

    public function getTelegramLinkedAttribute(): bool
    {
        return $this->isLinked();
    }

    public function unlinkTelegram(): void
    {
        $this->forceFill([
            'telegram_chat_id' => null,
            'telegram_user_id' => null,
            'link_code' => null,
            'link_code_expires_at' => null,
        ])->save();
    }

    public function project() { return $this->belongsTo(Project::class); }
    public function todos() { return $this->hasMany(Todo::class, 'portal_id'); }
}
