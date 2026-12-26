<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $fillable = ["name","description","status","api_key","client_key","requires_approval","human_approval","created_by","orchestrator_enabled","window_name","prompt_template","lease_mode","max_parallel"];
    protected $casts = ["requires_approval" => "boolean", "human_approval" => "boolean", "orchestrator_enabled" => "boolean", "runner_last_seen_at" => "datetime", "max_parallel" => "integer"];
    // Veritabanı varsayılanıyla aynı: yeni proje iş alımı açık doğar (orchestrator_enabled = iş alımı anahtarı)
    protected $attributes = ["orchestrator_enabled" => true];

    protected static function boot() {
        parent::boot();
        static::creating(function ($p) {
            if (empty($p->api_key)) $p->api_key = "dpk_" . bin2hex(random_bytes(20));
            if (empty($p->client_key)) $p->client_key = "cpk_" . bin2hex(random_bytes(20));
        });
    }
    public function owner() { return $this->belongsTo(User::class, 'created_by'); }

    /** Bildirimlerin gideceği sahip: sahipsiz eski projede platform işletmecisi. */
    public function effectiveOwner(): ?User { return $this->owner ?? User::primaryAdmin(); }
    public function todos() { return $this->hasMany(Todo::class); }
    public function portals() { return $this->hasMany(ClientPortal::class); }
    public function runners() { return $this->hasMany(Runner::class); }

    /** Katı kira modu: iş yalnız claim ile alınır, eski runner bu projede çalışamaz (docs/IS-KIRASI.md 3.5). */
    public function leaseStrict(): bool { return $this->lease_mode === 'strict'; }

    /** Proje türü (docs/ISTEM-ISI.md 3.1): code = bugünkü projeler (varsayılan), prompt = istem projesi. */
    public const KIND_CODE = 'code';
    public const KIND_PROMPT = 'prompt';

    /**
     * İstem projesi mi? Bu projede todo yoktur; yalnız araçsız istem işi (prompt_jobs) çalışır. Tür yalnız
     * `istem:proje-turu` komutuyla değişir (`kind` toplu atamaya kapalı). Sütun henüz yoksa (göç koşmadan) proje kod projesidir.
     */
    public function isPromptProject(): bool { return $this->kind === self::KIND_PROMPT; }

    /**
     * İş alımı anahtarı (panelde "İş alımı: Açık / Durduruldu"; docs/IS-KIRASI.md § 3.7). Kapalıyken
     * sunucu runner'a YENİ iş vermez (claim, status=open, karar ve onay kuyruğu boş döner); o an
     * süren iş bitene kadar sürer.
     */
    public function acceptsWork(): bool { return (bool) $this->orchestrator_enabled; }
    public function openTodosCount(): int { return $this->todos()->whereNotIn("status",["done","closed"])->count(); }
}
