<?php

namespace Tests\Feature;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Görev (todo) sıralama sözleşmesi.
 *
 * PORTAL (AdminApiController::portalData — müşteri portalı /portal/{clientKey}/p/{token};
 * token'sız "Ana Portal" 23.09.2026'da kapatıldı):
 *   SAF "son eklenen en üstte" → created_at DESC, eşitlikte id DESC.
 *   Statü gruplaması YOKTUR: kapatılmış yeni bir iş, açık ama eski bir işin
 *   üstünde görünür. Müşteri az önce yazdığı işi listenin başında bulur.
 *
 * ADMIN (AdminApiController::project):
 *   Statü grubu KORUNUR ('decision' → open → in_progress → review → done → closed),
 *   ÖNCELİK GRUPLAMASI YOKTUR (03.09.2026'da kaldırıldı). Grup içinde SON EKLENEN
 *   EN ÜSTTE: created_at DESC, eşitlikte id DESC. Böylece eski bir "critical" iş,
 *   yeni gönderilen işlerin üstünde asılı kalmaz; son işler takip edilebilir.
 */
class PortalTodoOrderingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Belirtilen created_at ile todo üretir.
     * created_at fillable olmadığı için model üzerinden zorlanır.
     */
    private function todoAt(Project $project, string $title, string $status, string $createdAt, ?ClientPortal $portal = null, string $priority = 'medium'): Todo
    {
        $todo = $project->todos()->create([
            'title'     => $title,
            'status'    => $status,
            'priority'  => $priority,
            'portal_id' => $portal?->id,
            'approved'  => true,
        ]);

        $todo->forceFill(['created_at' => $createdAt])->save();

        return $todo->fresh();
    }

    /**
     * MySQL FIELD() sqlite'ta yoktur. Admin ucu (project) FIELD ile gruplar —
     * uygulama kodunu bozmadan test edebilmek için sqlite bağlantısına aynı
     * semantikte bir FIELD shim'i takılır (0 = listede yok, MySQL ile birebir).
     */
    private function registerSqliteFieldFunction(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $pdo = $connection->getPdo();
        $impl = function ($value, ...$list) {
            $index = array_search((string) $value, array_map('strval', $list), true);
            return $index === false ? 0 : $index + 1;
        };

        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('FIELD', $impl, -1); // PHP 8.4+ Pdo\Sqlite
        } else {
            $pdo->sqliteCreateFunction('FIELD', $impl, -1);
        }
    }

    // ── Token'sız ana portal kapalı ─────────────────────────────────────────

    public function test_tokensiz_ana_portal_kapali(): void
    {
        $project = Project::create(['name' => 'Kapalı Ana Portal']);
        $this->todoAt($project, 'Gizli iş', 'open', '2026-08-01 09:00:00');

        $this->getJson("/api/portal/{$project->client_key}")->assertNotFound();
    }

    // ── Sıralama ─────────────────────────────────────────────────────────────

    public function test_portal_todolari_statuden_bagimsiz_son_eklenen_en_ustte_siralar(): void
    {
        $project = Project::create(['name' => 'Sıralama Projesi']);
        $portal  = ClientPortal::create(['project_id' => $project->id, 'name' => 'Müşteri']);

        // Ekleme sırası bilerek karıştırıldı: id sırası da, statü sırası da
        // beklenen sonuçtan farklı → yalnız created_at DESC testi geçirir.
        $eski  = $this->todoAt($project, 'En eski iş', 'open', '2026-08-01 09:00:00', $portal);
        $yeni  = $this->todoAt($project, 'En yeni iş', 'closed', '2026-08-12 18:30:00', $portal);
        $orta  = $this->todoAt($project, 'Ortadaki iş', 'done', '2026-08-05 12:00:00', $portal);

        $res = $this->getJson("/api/portal/{$project->client_key}/p/{$portal->token}");

        $res->assertOk();
        $this->assertSame(
            [$yeni->id, $orta->id, $eski->id],
            collect($res->json('todos'))->pluck('id')->all(),
            'Portal saf created_at DESC sıralamalı olmalı (statü grubu yok).'
        );
        $this->assertSame('En yeni iş', $res->json('todos.0.title'));
        $this->assertSame(3, $res->json('stats.total'));
    }

    public function test_portalda_kapali_yeni_is_acik_eski_isin_ustunde_kalir(): void
    {
        $project = Project::create(['name' => 'Statü Grubu Yok']);
        $portal  = ClientPortal::create(['project_id' => $project->id, 'name' => 'Müşteri']);

        $acikEski   = $this->todoAt($project, 'Açık ama eski', 'open', '2026-07-01 08:00:00', $portal);
        $devamEski  = $this->todoAt($project, 'Devam ediyor, eski', 'in_progress', '2026-07-02 08:00:00', $portal);
        $kapaliYeni = $this->todoAt($project, 'Kapatıldı ama yeni', 'closed', '2026-08-13 08:00:00', $portal);

        $todos = $this->getJson("/api/portal/{$project->client_key}/p/{$portal->token}")->assertOk()->json('todos');

        $this->assertSame(
            [$kapaliYeni->id, $devamEski->id, $acikEski->id],
            collect($todos)->pluck('id')->all()
        );
    }

    // ── Müşteri portalı (clientKey + portalToken) ───────────────────────────

    public function test_musteri_portali_todolari_son_eklenen_en_ustte_siralar(): void
    {
        $project = Project::create(['name' => 'Portal Projesi']);
        $portal  = ClientPortal::create(['project_id' => $project->id, 'name' => 'Müşteri A']);
        $digeri  = ClientPortal::create(['project_id' => $project->id, 'name' => 'Müşteri B']);

        $eski = $this->todoAt($project, 'A - eski', 'review', '2026-08-02 10:00:00', $portal);
        $yeni = $this->todoAt($project, 'A - yeni', 'done', '2026-08-11 10:00:00', $portal);
        $orta = $this->todoAt($project, 'A - orta', 'open', '2026-08-06 10:00:00', $portal);

        // Karışmaması gereken kayıtlar: başka portal + portalsız (proje geneli)
        $this->todoAt($project, 'B - yabancı', 'open', '2026-08-14 10:00:00', $digeri);
        $this->todoAt($project, 'Portalsız iş', 'open', '2026-08-14 11:00:00');

        $res = $this->getJson("/api/portal/{$project->client_key}/p/{$portal->token}");

        $res->assertOk();
        $this->assertSame(
            [$yeni->id, $orta->id, $eski->id],
            collect($res->json('todos'))->pluck('id')->all(),
            'Müşteri portalı da saf created_at DESC sıralamalı olmalı.'
        );
        $this->assertSame($portal->id, $res->json('portal.id'));
        $this->assertSame(3, $res->json('stats.total'));
    }

    public function test_portalda_ayni_created_at_degerinde_yeni_kayit_ustte_kalir(): void
    {
        $project = Project::create(['name' => 'Eşitlik Bozucu']);
        $portal  = ClientPortal::create(['project_id' => $project->id, 'name' => 'Müşteri']);

        $ilk  = $this->todoAt($project, 'Aynı saniye - ilk', 'open', '2026-08-10 14:00:00', $portal);
        $son  = $this->todoAt($project, 'Aynı saniye - son', 'open', '2026-08-10 14:00:00', $portal);
        $daha = $this->todoAt($project, 'Aynı saniye - daha da son', 'done', '2026-08-10 14:00:00', $portal);

        $todos = $this->getJson("/api/portal/{$project->client_key}/p/{$portal->token}")->assertOk()->json('todos');

        $this->assertSame(
            [$daha->id, $son->id, $ilk->id],
            collect($todos)->pluck('id')->all(),
            'created_at eşitse id DESC ile bozulmalı (en son eklenen en üstte).'
        );
    }

    public function test_gecersiz_portal_tokeni_404_doner(): void
    {
        $project = Project::create(['name' => 'Token Kontrolü']);
        $this->todoAt($project, 'Gizli iş', 'open', '2026-08-10 14:00:00');

        $this->getJson("/api/portal/{$project->client_key}/p/ppk_yok")->assertNotFound();
    }

    // ── Admin görünümü (statü grubu korunur, öncelik gruplamaz, grup içi yeni üstte) ──

    private function adminUserAndProject(string $name): array
    {
        $user    = User::factory()->create(['role' => 'user']);
        $project = Project::create(['name' => $name, 'created_by' => $user->id]);

        return [$user, $project];
    }

    private function adminTodoIds(User $user, Project $project, string $queryString = ''): array
    {
        $res = $this->actingAs($user, 'web')->getJson("/api/admin/projects/{$project->id}{$queryString}");
        $res->assertOk();

        return collect($res->json('todos'))->pluck('id')->all();
    }

    public function test_admin_gorunumu_oncelige_gore_gruplamaz_grup_icinde_en_yeni_ustte(): void
    {
        $this->registerSqliteFieldFunction();
        [$user, $project] = $this->adminUserAndProject('Admin Sıralama');

        // Aynı statü (open), karışık öncelik + karışık ekleme sırası:
        // yalnız created_at DESC geçirir — öncelik sıraya etki ETMEMELİ.
        $openHighEski  = $this->todoAt($project, 'Açık/Yüksek eski',  'open', '2026-08-01 09:00:00', null, 'high');
        $openLowYeni   = $this->todoAt($project, 'Açık/Düşük en yeni', 'open', '2026-08-13 09:00:00', null, 'low');
        $openHighOrta  = $this->todoAt($project, 'Açık/Yüksek orta',  'open', '2026-08-09 09:00:00', null, 'high');

        // Ekran görüntüsündeki şikâyet: eski "critical" tamamlanmış iş, yeni
        // tamamlanmış işin üstünde asılı kalıyordu → artık yeni olan üstte.
        $doneCriticalEski = $this->todoAt($project, 'Tamamlandı/Kritik eski', 'done', '2026-08-24 09:56:00', null, 'critical');
        $doneHighYeni     = $this->todoAt($project, 'Tamamlandı/Yüksek yeni', 'done', '2026-09-03 15:59:00', null, 'high');

        $this->assertSame(
            [$openLowYeni->id, $openHighOrta->id, $openHighEski->id, $doneHighYeni->id, $doneCriticalEski->id],
            $this->adminTodoIds($user, $project),
            'Admin: statü grubu korunur (open önce), grup içinde önceliğe bakılmaksızın created_at DESC.'
        );
    }

    public function test_admin_gorunumu_karar_bekleyen_is_yeni_islerin_de_ustunde_kalir(): void
    {
        $this->registerSqliteFieldFunction();
        [$user, $project] = $this->adminUserAndProject('Admin Karar');

        $kararEski   = $this->todoAt($project, 'Karar bekliyor, eski', 'decision',    '2026-07-01 08:00:00', null, 'low');
        $devamOrta   = $this->todoAt($project, 'Devam ediyor',         'in_progress', '2026-08-01 08:00:00', null, 'high');
        $acikYeni    = $this->todoAt($project, 'Açık, yeni',           'open',        '2026-08-20 08:00:00', null, 'medium');
        $bittiEnYeni = $this->todoAt($project, 'Bitti, en yeni',       'done',        '2026-09-03 08:00:00', null, 'critical');

        $this->assertSame(
            [$kararEski->id, $acikYeni->id, $devamOrta->id, $bittiEnYeni->id],
            $this->adminTodoIds($user, $project),
            'decision en başta; open, in_progress; done en sonda — en yeni iş bile statü grubunu aşamaz.'
        );
    }

    public function test_admin_gorunumu_statu_filtresinde_de_en_yeni_ustte(): void
    {
        $this->registerSqliteFieldFunction();
        [$user, $project] = $this->adminUserAndProject('Admin Filtre');

        $doneCriticalEski = $this->todoAt($project, 'Bitti kritik eski', 'done', '2026-08-24 09:00:00', null, 'critical');
        $doneLowYeni      = $this->todoAt($project, 'Bitti düşük yeni',  'done', '2026-09-02 09:00:00', null, 'low');
        $doneMedOrta      = $this->todoAt($project, 'Bitti orta',        'done', '2026-08-30 09:00:00', null, 'medium');
        $this->todoAt($project, 'Açık — filtre dışı', 'open', '2026-09-03 09:00:00', null, 'critical');

        $this->assertSame(
            [$doneLowYeni->id, $doneMedOrta->id, $doneCriticalEski->id],
            $this->adminTodoIds($user, $project, '?status=done'),
            'Panel filtresi (?status=done) de öncelikten bağımsız created_at DESC vermeli.'
        );
    }

    public function test_admin_gorunumu_ayni_created_at_degerinde_son_eklenen_ustte(): void
    {
        $this->registerSqliteFieldFunction();
        [$user, $project] = $this->adminUserAndProject('Admin Eşitlik');

        $ilk = $this->todoAt($project, 'Aynı saniye - ilk', 'done', '2026-08-10 14:00:00', null, 'critical');
        $son = $this->todoAt($project, 'Aynı saniye - son', 'done', '2026-08-10 14:00:00', null, 'low');

        $this->assertSame(
            [$son->id, $ilk->id],
            $this->adminTodoIds($user, $project),
            'created_at eşitse id DESC (son eklenen üstte), öncelik devreye girmez.'
        );
    }
}
