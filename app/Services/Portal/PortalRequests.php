<?php

namespace App\Services\Portal;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Services\UserNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Portal talebi — TEK YER (04.11.2026). Portal sayfası (AdminApiController::portalCreateTodo) ve Telegram
 * (/yeni, App\Services\Telegram\TelegramCommands) aynı kuraldan geçer:
 *
 *   • Talep HER ZAMAN sahibin onayını bekler (`approved=false`) ve `portal_id` doludur: onay kapısı portal işini hiçbir
 *     kipte "güvenilir kaynak" (portal_id NULL) sanamaz. `assigned_agent` boş kalır. Tek istisna: sahibin panelden
 *     açtığı "otomatik onay" portalı (`auto_approve`, 15.11.2026): portalın kendi anahtarıyla gelen web talebi onaylı
 *     doğar, `portal_id` yine doludur. Kişisel kısa erişim ve Telegram talebi yine onay bekler.
 *   • İçerik güvenilmeyen veridir; başlık açıklamanın etiketsiz ilk 80 harfidir.
 *   • Sahibe haber dış çağrıdır: `create` yalnız veritabanına yazar, `notifyOwner` ayrıca ve işlem DIŞINDA çağrılır.
 *   • Portal satırı kilitlenir ve kilit altında yeniden denetlenir (açık, aynı proje, isteğe bağlı ek koşul ör. Telegram
 *     bağı): silme ya da bağ kaldırma ile yarışan talep açılmaz (Astra, 04.11.2026). Dönüş: iş ya da null (portal yok/kapalı).
 *   • İstem projesinde (docs/ISTEM-ISI.md 3.1) talep açılmaz: null döner (12.12.2026).
 */
class PortalRequests
{
    public const MAX_DESCRIPTION = 20000;

    /**
     * @param  list<string>  $images  public diskteki görsel yolları (doğrulanmış)
     * @param  (\Closure(ClientPortal): bool)|null  $stillAllowed  kilitli portalla ek yetki denetimi
     * @param  bool  $viaPortalToken  talep portalın KENDİ anahtarıyla web ucundan mı geldi? Otomatik onay yalnız bu yolda
     *                                geçerlidir: kişisel kısa erişim (pak_) ve Telegram /yeni her zaman onay bekler.
     */
    public function create(Project $project, ClientPortal $portal, string $description, string $priority = 'medium',
        array $images = [], ?string $personRef = null, ?\Closure $stillAllowed = null, bool $viaPortalToken = false): ?Todo
    {
        // İstem projesinde todo yoktur (docs/ISTEM-ISI.md 3.1): talep açılmaz. Kontrollü ret: Telegram /yeni "açılmadı"
        // der, istisna (500) olmaz. Tür aşağıda kilit altında yeniden okunur (istem:proje-turu ile yarış).
        if ($project->isPromptProject()) {
            return null;
        }

        return DB::transaction(function () use ($project, $portal, $description, $priority, $images, $personRef, $stillAllowed, $viaPortalToken) {
            $locked = ClientPortal::query()->whereKey($portal->id)->lockForUpdate()->first();
            if (! $locked || ! $locked->is_active || (int) $locked->project_id !== (int) $project->id
                || ($stillAllowed && ! $stillAllowed($locked))) {
                return null;
            }
            if (Project::query()->whereKey($project->id)->sharedLock()->first()?->isPromptProject()) {
                return null;
            }

            return $this->insert($project, $locked, $description, $priority, $images, $personRef,
                $viaPortalToken && $personRef === null && self::autoApproves($project, $locked));
        });
    }

    /**
     * Portal ayarı talebi onaylı doğurur mu? Yalnız sahibin açtığı "otomatik onay" portalında (15.11.2026, Mizansen
     * isteği). Portal ya da proje "yalnız insan onayı" kipindeyse insan onayı kazanır. Proje bayrağı satırdan
     * paylaşımlı kilitle okunur: talep işlemi bitene kadar proje kipi değişemez (Astra 15.11.2026, yarış bulgusu).
     */
    public static function autoApproves(Project $project, ClientPortal $portal): bool
    {
        return (bool) $portal->auto_approve
            && ! $portal->human_approval
            && ! (bool) Project::whereKey($project->id)->sharedLock()->value('human_approval');
    }

    private function insert(Project $project, ClientPortal $portal, string $description, string $priority, array $images,
        ?string $personRef, bool $auto): Todo
    {
        return $project->todos()->create([
            'title' => Str::limit(strip_tags($description), 80, ''),
            'description' => $description,
            'priority' => in_array($priority, ['low', 'medium', 'high', 'critical'], true) ? $priority : 'medium',
            'status' => 'open',
            'portal_id' => $portal->id,
            'portal_person_ref' => $personRef,
            'images' => $images !== [] ? array_values($images) : null,
            // GÜVENLİK (#8): portal kimliği doğrulamasız ya da yalnız portal kişisi + içerik güvenilmez → onay bekler.
            // Tek istisna sahibin açtığı otomatik onay; onay bir insandan gelmediği için approved_by boş kalır.
            'approved' => $auto,
            'approved_at' => $auto ? now() : null,
        ]);
    }

    /**
     * Sahibe haber: portal talebi onay bekler; haber verilmezse kimse bakmaz (26.10.2026). Gönderim hatası talebi
     * düşürmez. Bildirimi kapalı portalda gitmez (notify_owner=false; merkezin deneme portalı, 27.10.2026).
     */
    public function notifyOwner(Project $project, ClientPortal $portal, Todo $todo, string $via = ''): void
    {
        if (! $portal->notify_owner) {
            return;
        }
        rescue(fn () => app(UserNotifier::class)->notifyProjectOwner($project, sprintf(
            "📨 <b>Yeni portal talebi</b>%s — %s · %s\n%s\n\n%s",
            $via !== '' ? ' ('.e($via).')' : '', e($project->name), e($portal->name),
            e($todo->title !== '' ? $todo->title : 'Görselli talep'),
            $todo->approved
                ? 'Otomatik onaylandı (portal ayarı): runner işi sıradaki turda alır.'
                : 'Onayınızı bekliyor: panelden onaylayın ya da kapatın.'
        )), report: false);
    }
}
