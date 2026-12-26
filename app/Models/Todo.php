<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Todo extends Model
{
    /**
     * Yönetici talimatı (iç not) alanları — müşteriye dönen yanıtlarda GİZLENİR.
     * Portal uçları hideAdminNote()/hideAdminNoteIn() ile bu kümeyi saklar.
     */
    public const ADMIN_NOTE_FIELDS = ["admin_note", "admin_note_by", "admin_note_at"];

    /** "İş bitti" sayılan statüler — bitiş damgası (completed_at) bu kümede dolar. */
    public const FINISHED_STATUSES = ["done", "closed"];

    protected $fillable = ["project_id","portal_id","title","description","status","priority","assigned_agent","images","approved","approved_at","approved_by","created_by","due_date",
        // Karar (decision) mekanizması — ajan karar noktasında işi kullanıcıya geri gönderir
        "decision_question","decision_options","decision_answer","decision_session_id","decision_requested_at","decision_answered_at",
        // Yönetici talimatı — panelden yazılır, ajan müşteri açıklamasının ÜSTÜNDE tutar
        "admin_note","admin_note_by","admin_note_at",
        // Portala kısa erişimle (pak_) yazan kişinin kimliği (docs/PORTAL-WIDGET.md "Kısa erişim"; denetim)
        "portal_person_ref"];
    protected $casts = ["images" => "array", "approved" => "boolean", "approved_at" => "datetime", "due_date" => "date",
        "decision_options" => "array", "decision_requested_at" => "datetime", "decision_answered_at" => "datetime",
        "admin_note_at" => "datetime", "completed_at" => "datetime",
        // Karar sürümü: her yeni soruda artar; Telegram düğmesi buna bağlıdır. Toplu atamaya KAPALI (App\Services\Decisions yazar).
        "decision_version" => "integer",
        // Sorunun sıralı görselleri (App\Services\Decisions\DecisionImages; özel disk). Toplu atamaya KAPALI.
        "decision_images" => "array"];

    /**
     * Bitiş damgası TEK dikiş noktası.
     *
     * Statüyü yazan birden çok yol var (dev API updateStatus, panel
     * updateTodoStatus, karar akışı requestDecision, blade AdminController,
     * ajanın açtığı todo'lar…). Damga mantığı controller'lara kopyalanmaz;
     * her Eloquent kaydı bu olaydan geçer.
     *
     * NOT: `Todo::where(...)->update(...)` gibi TOPLU sorgular model olayını
     * tetiklemez — statü yazan yeni kod Eloquent örneği üzerinden kaydetmelidir.
     */
    protected static function booted(): void
    {
        static::saving(function (Todo $todo) {
            $todo->syncCompletionStamp();
            $todo->syncApprovalOnDone();
        });

        // İstem projesinde todo yoktur (docs/ISTEM-ISI.md 3.1) — todo açan BÜTÜN yolların değişmez kuralı. Uçlar bunu
        // önce kendileri denetler ve açık hata döner (403/422); bu olay son kattır. Proje ilişkiye bağlanmadan okunur:
        // bağlansaydı todo'yu döndüren yanıtlara projenin anahtarları da girerdi. Paylaşımlı kilit: işlem içindeki
        // yollarda istem:proje-turu (satırı yazma kilidiyle değiştirir) bu todo kaydedilene kadar bekler.
        static::creating(function (Todo $todo) {
            if ($todo->project_id && Project::query()->whereKey($todo->project_id)->sharedLock()->first()?->isPromptProject()) {
                throw new \App\Services\PromptJobs\PromptProjectTodoException();
            }
        });
    }

    /**
     * done/closed → damga BOŞSA now() (ilk bitiş anı korunur: done→closed
     * geçişi damgayı DEĞİŞTİRMEZ). Diğer statüler → damga NULL (iş yeniden
     * açıldıysa bitiş bilgisi yanlış olur).
     *
     * Bilinçli olarak `isDirty('status')` kontrolü YOK: statü zaten done olan
     * ama damgası boş kalmış eski bir kayıt, herhangi bir kayıt işleminde
     * kendiliğinden damgalanır (backfill'i kaçırmış satırlar için emniyet).
     */
    public function syncCompletionStamp(): void
    {
        if (in_array($this->status, self::FINISHED_STATUSES, true)) {
            if ($this->completed_at === null) {
                $this->completed_at = now();
            }
            return;
        }

        $this->completed_at = null;
    }

    /**
     * "İş yapıldıysa fiilen onaylıdır" değişmezi.
     *
     * AI onay modunda (requires_approval=1, human_approval=0) GÜVENİLİR kaynaklı
     * todo'lar `approved=false` doğar; onay kapısı onları "approved VEYA
     * portal_id NULL" kuralıyla zaten geçirir ve orkestratör işi bitirir. Ama
     * `/approve` yalnız portal kuyruğu için çağrıldığından bayrak hiç true
     * olmuyordu → tamamlanmış görevler panelde "Onay bekliyor" görünüyordu.
     *
     * Bu yüzden `done`a geçen iş onaylı sayılır. `closed` için YAPILMAZ:
     * approver'ın RED yolu onaylamadan closed'a çekmektir — orada
     * `approved=false` anlamlı bir durumdur.
     *
     * Zaten onaylı kayda dokunulmaz (approved_at korunur). Onay bir insandan
     * gelmediği için `approved_by` NULL bırakılır.
     */
    public function syncApprovalOnDone(): void
    {
        if ($this->status !== "done" || $this->approved) {
            return;
        }

        $this->approved = true;
        $this->approved_at = now();
        $this->approved_by = null;
    }

    public function project() { return $this->belongsTo(Project::class); }
    public function comments() { return $this->hasMany(TodoComment::class)->orderBy("created_at"); }
    public function portal() { return $this->belongsTo(ClientPortal::class, 'portal_id'); }
    /** İşi açan zamanlı görev turu (yalnız runner işi türünde; bağ tur kaydında: scheduled_task_runs.todo_id). */
    public function scheduledRun() { return $this->hasOne(ScheduledTaskRun::class, 'todo_id'); }

    /**
     * Runner'ın iş sırası: önce öncelik, aynı öncelikte EN ESKİ iş önce (02.11.2026, Aydın kararı).
     * Eskiden "yeni önce"ydi: yeni yüksek öncelikli iş geldikçe eski iş günlerce bekliyordu
     * (rotasinav-kanal #720). İş veren iki yol — claim (LeaseService::pickOpen) ve eski akışın
     * status=open listesi — sırayı yalnız buradan alır.
     */
    public function scopeInQueueOrder($q)
    {
        // FIELD() yerine CASE: sıralama aynı (eşleşmeyen değer 0 ile başa gelir), sorgu her motorda koşar.
        return $q->orderByRaw(
            "CASE priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2"
            . " WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 0 END"
        )->orderBy("created_at")->orderBy("id");
    }

    /**
     * Yönetici talimatını yanıttan gizler (müşteri portalı için).
     * Not iç nottur: portalda ne değeri ne de alan adı görünmelidir.
     */
    public function hideAdminNote(): static
    {
        return $this->makeHidden(self::ADMIN_NOTE_FIELDS);
    }

    /**
     * Aynı gizlemeyi bir todo koleksiyonuna uygular (portal listelemeleri).
     * Model dışı/boş değerlerde sessizce geçer.
     */
    public static function hideAdminNoteIn($todos)
    {
        if ($todos instanceof Todo) {
            return $todos->hideAdminNote();
        }
        $items = $todos instanceof \Illuminate\Contracts\Pagination\Paginator
            || $todos instanceof \Illuminate\Pagination\AbstractPaginator
            ? $todos->getCollection()
            : $todos;

        if ($items instanceof \Illuminate\Support\Collection) {
            $items->each(fn($t) => $t instanceof Todo ? $t->hideAdminNote() : null);
        }
        return $todos;
    }

    /**
     * Karar cevaplandı ama runner işi henüz almadı: durum 'decision' kalır, runner sırası gelince alır
     * (LeaseService::pickDecision). Ekran karşılığı: resources/js/lib/todoDurum.js.
     */
    public const DECISION_ANSWERED_LABEL = "Karar verildi · sırada";

    public function decisionAnswered(): bool {
        return $this->status === "decision" && trim((string) $this->decision_answer) !== "";
    }

    public function statusLabel(): string {
        if ($this->decisionAnswered()) {
            return self::DECISION_ANSWERED_LABEL;
        }
        return match($this->status) { "open"=>"Açık","in_progress"=>"Devam Ediyor","review"=>"İncelemede","done"=>"Tamamlandı","closed"=>"Kapatıldı","decision"=>"Karar Bekliyor", default=>$this->status };
    }
    public function priorityLabel(): string {
        return match($this->priority) { "low"=>"Düşük","medium"=>"Orta","high"=>"Yüksek","critical"=>"Kritik", default=>$this->priority };
    }
}
