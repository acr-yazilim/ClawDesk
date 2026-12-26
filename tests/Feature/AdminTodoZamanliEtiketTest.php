<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Panel "⏰ Zamanlı" etiketi (26.10.2026, Aydın: "açık ve zamanlıysa zamanlı etiketi de olsun").
 *
 *   • GET /api/admin/projects/{id} her işe `zamanli` alanı koyar: zamanlı görevin bir turu açtıysa
 *     {gorev, an}, değilse null. Bağ tur kaydındadır (scheduled_task_runs.todo_id).
 *   • Etiket durumdan bağımsızdır (açık, süren, biten iş).
 *   • 04.11.2026: görevin saat dilimi ve (etkinse) sonraki çalışma anı da gelir; kart gecikmeyi bunlardan yazar.
 *   • İş sayısı arttıkça sorgu sayısı artmaz (iki ek sorgu, iş başına sorgu yok).
 *   • İç ilişki yanıta sızmaz; sahiplik kapısı aynen sürer.
 */
class AdminTodoZamanliEtiketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function sahip(): User
    {
        return User::factory()->subscribed()->create();
    }

    private function proje(User $sahip): Project
    {
        return Project::create(['name' => 'Kanal '.uniqid(), 'created_by' => $sahip->id]);
    }

    private function gorev(User $sahip, Project $proje, string $baslik): ScheduledTask
    {
        return ScheduledTask::create([
            'user_id' => $sahip->id,
            'project_id' => $proje->id,
            'kind' => ScheduledTask::KIND_JOB,
            'title' => $baslik,
            'body' => 'Haftalık rapor yaz.',
            'cron' => '40 20 * * 0',
            'timezone' => 'Europe/Istanbul',
            'next_run_at' => now()->addWeek(),
        ]);
    }

    private function zamanliIs(ScheduledTask $gorev, string $durum, string $an): Todo
    {
        $todo = $gorev->project->todos()->create(['title' => '⏰ '.$gorev->title, 'description' => 'GÖREV: rapor',
            'status' => $durum, 'priority' => 'low', 'approved' => true]);
        ScheduledTaskRun::create(['scheduled_task_id' => $gorev->id, 'scheduled_for' => Carbon::parse($an, 'UTC'),
            'outcome' => ScheduledTaskRun::QUEUED, 'todo_id' => $todo->id]);

        return $todo;
    }

    private function isler(User $kim, Project $proje): array
    {
        $yanit = $this->actingAs($kim, 'web')->getJson("/api/admin/projects/{$proje->id}");
        $yanit->assertOk();

        return collect($yanit->json('todos'))->keyBy('id')->all();
    }

    public function test_zamanli_is_gorev_adi_ve_tur_aniyla_isaretlenir_obur_is_null(): void
    {
        $sahip = $this->sahip();
        $proje = $this->proje($sahip);
        $gorev = $this->gorev($sahip, $proje, 'Kanal: haftalık rakip ve hoca araştırması');
        $zamanli = $this->zamanliIs($gorev, 'open', '2026-10-25 17:40:00');
        $plan = $proje->todos()->create(['title' => 'Kanal üretim: AGS.SOZ.01.03', 'status' => 'open', 'priority' => 'high']);

        $isler = $this->isler($sahip, $proje);

        $this->assertSame([
            'gorev' => 'Kanal: haftalık rakip ve hoca araştırması',
            'an' => '2026-10-25T17:40:00+00:00',
            'saat_dilimi' => 'Europe/Istanbul',
            'sonraki' => $gorev->next_run_at->toIso8601String(),
        ], $isler[$zamanli->id]['zamanli']);
        $this->assertArrayHasKey('zamanli', $isler[$plan->id]);
        $this->assertNull($isler[$plan->id]['zamanli']);
        $this->assertArrayNotHasKey('scheduled_run', $isler[$zamanli->id]);   // iç ilişki yanıta sızmaz
    }

    public function test_etiket_durumdan_bagimsiz_bitmis_zamanli_is_de_isaretli(): void
    {
        $sahip = $this->sahip();
        $proje = $this->proje($sahip);
        $gorev = $this->gorev($sahip, $proje, 'Haftalık özet');
        $acik = $this->zamanliIs($gorev, 'open', '2026-10-25 17:40:00');
        $biten = $this->zamanliIs($gorev, 'done', '2026-10-18 17:40:00');

        $isler = $this->isler($sahip, $proje);

        $this->assertSame('Haftalık özet', $isler[$acik->id]['zamanli']['gorev']);
        $this->assertSame('2026-10-18T17:40:00+00:00', $isler[$biten->id]['zamanli']['an']);

        // Durum süzgeci aynen çalışır; süzülen listede de alan dolu
        $acikListe = $this->actingAs($sahip, 'web')->getJson("/api/admin/projects/{$proje->id}?status=open")->json('todos');
        $this->assertSame([$acik->id], array_column($acikListe, 'id'));
        $this->assertSame('Haftalık özet', $acikListe[0]['zamanli']['gorev']);
    }

    public function test_zaman_satiri_alanlari_saat_dilimi_sonraki_an_ve_bitis_damgasi(): void
    {
        $sahip = $this->sahip();
        $proje = $this->proje($sahip);
        $gorev = $this->gorev($sahip, $proje, 'Kanal: haftalık rakip ve hoca araştırması');
        $gorev->update(['timezone' => 'Europe/Berlin', 'next_run_at' => Carbon::parse('2026-11-08 17:40:00', 'UTC')]);
        $acik = $this->zamanliIs($gorev, 'open', '2026-11-01 17:40:00');
        $biten = $this->zamanliIs($gorev, 'done', '2026-10-25 17:40:00');
        Todo::whereKey($biten->id)->update(['completed_at' => Carbon::parse('2026-10-26 07:15:00', 'UTC')]);

        $isler = $this->isler($sahip, $proje);

        $this->assertSame('Europe/Berlin', $isler[$acik->id]['zamanli']['saat_dilimi']);
        $this->assertSame('2026-11-08T17:40:00+00:00', $isler[$acik->id]['zamanli']['sonraki']);
        $this->assertSame('2026-11-01T17:40:00+00:00', $isler[$acik->id]['zamanli']['an']);
        $this->assertNull($isler[$acik->id]['completed_at']);
        // Biten iş: kart "Bitti … geç" satırını işin kendi bitiş damgasından yazar
        $this->assertSame('2026-10-26T07:15:00.000000Z', $isler[$biten->id]['completed_at']);

        // Durdurulmuş görev: sonraki çalışma yok (next_run_at dolu olsa da)
        $gorev->update(['active' => false]);
        $this->assertNull($this->isler($sahip, $proje)[$acik->id]['zamanli']['sonraki']);

        // Saat dilimi boşsa varsayılan
        $gorev->update(['active' => true, 'timezone' => '']);
        $this->assertSame(config('zamanli.default_timezone'), $this->isler($sahip, $proje)[$acik->id]['zamanli']['saat_dilimi']);
    }

    public function test_is_sayisi_artinca_sorgu_sayisi_artmaz(): void
    {
        $sahip = $this->sahip();
        $proje = $this->proje($sahip);
        $gorev = $this->gorev($sahip, $proje, 'Haftalık özet');
        $this->zamanliIs($gorev, 'done', '2026-10-04 17:40:00');

        $say = function () use ($sahip, $proje): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->isler($sahip, $proje);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $bir = $say();
        foreach (['2026-10-11', '2026-10-18', '2026-10-25'] as $gun) {
            $this->zamanliIs($gorev, 'done', "{$gun} 17:40:00");
        }
        $this->assertSame($bir, $say());
    }

    public function test_baskasinin_projesi_acilmaz(): void
    {
        $sahip = $this->sahip();
        $proje = $this->proje($sahip);
        $this->zamanliIs($this->gorev($sahip, $proje, 'Gizli görev'), 'open', '2026-10-25 17:40:00');

        $this->actingAs(User::factory()->subscribed()->create(), 'web')
            ->getJson("/api/admin/projects/{$proje->id}")
            ->assertNotFound();
    }
}
