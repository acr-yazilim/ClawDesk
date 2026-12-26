<?php
namespace App\Http\Controllers\Api;

use App\Models\Project;
use App\Models\ClientPortal;
use App\Models\Todo;
use App\Models\User;
use App\Services\Decisions\DecisionService;
use App\Services\Decisions\DecisionTelegram;
use App\Services\Estimates\EstimateService;
use App\Services\PortalErisimi;
use App\Services\WorkTime;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class AdminApiController
{
    /**
     * İstem projesinde (docs/ISTEM-ISI.md 3.1) todo ve portal yoktur: açma istekleri 500 yerine açık 422 alır. Todo modeli
     * de son kat olarak reddeder (PromptProjectTodoException).
     */
    private static function promptProjectDenied(Project $project, string $message): ?JsonResponse
    {
        return $project->isPromptProject()
            ? response()->json(['message' => $message, 'error' => 'prompt_project'], 422)
            : null;
    }

    /**
     * Kullanıcının kendi projesine eriştiğini doğrula
     */
    private function userProject($id): Project
    {
        $user = Auth::guard('web')->user();
        if ($user->isAdmin()) {
            return Project::findOrFail($id);
        }
        return $user->projects()->findOrFail($id);
    }

    public function projects(Request $request): JsonResponse
    {
        $user = Auth::guard('web')->user();

        // Admin varsayılan olarak yalnız KENDİ projelerini görür; scope=all ile tümüne bakar.
        // Non-admin için scope yok sayılır — her zaman kendi projeleri.
        $showAll = $user->isAdmin() && $request->input('scope') === 'all';
        $query = $showAll ? Project::query() : $user->projects();

        if ($showAll) {
            $query->with('owner:id,name');
        }

        // Sayfalama — per_page güvenli sınırlar içinde tutulur (kötüye kullanım/DoS engeli)
        $perPage = (int) $request->input('per_page', 12);
        $perPage = max(3, min($perPage, 60));

        $paginator = $query->withCount([
            'todos',
            'todos as open_todos_count' => fn($q) => $q->whereNotIn('status', ['done', 'closed']),
            'portals',
        ])
            // En çok açık işi (bitmemiş, kapanmamış) olan proje en üstte durur.
            // Eşitlikte yeni proje önce gelir; id sıralamayı sayfalar arasında sabitler.
            ->orderByDesc('open_todos_count')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // Yöneticinin "tümü" görünümünde başkalarının proje anahtarları (runner'ın
        // iş çektiği api_key, portal kökü client_key) listeye GİRMEZ.
        $items = collect($paginator->items())->each(function (Project $p) use ($user) {
            if ((int) $p->created_by !== (int) $user->id) {
                $p->makeHidden(['api_key', 'client_key']);
            }
        })->all();

        // 'projects' geriye dönük uyumlu düz dizi olarak kalır; sayfa meta ayrı alanda
        return response()->json([
            'projects' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function createProject(Request $request): JsonResponse
    {
        $user = Auth::guard('web')->user();

        $request->validate(['name' => 'required|string|max:255']);

        try {
            $project = app(\App\Services\Projects\ProjectCreator::class)->create($user, $request->name);
        } catch (\App\Services\Projects\ProjectLimitException $e) {
            return response()->json(['message' => $e->getMessage(), 'requires_subscription' => true], 403);
        }

        return response()->json(['success' => true, 'project' => $project], 201);
    }

    public function project($id): JsonResponse
    {
        $project = $this->userProject($id);
        $project->load('portals');

        // Zamanlı etiketi (26.10.2026, Aydın): işi açan zamanlı tur ve görevin başlığı. İki ek sorgu, iş başına sorgu yok.
        // 04.11.2026 (Aydın: "zamanlı yazanlarda ne zaman yapılacağı, yapılmadıysa ne kadar geciktiği yazsın"): görevin
        // saat dilimi ve sonraki çalışma anı da aynı sorguyla gelir. Gecikmeyi kart hesaplar (resources/js/lib/zamanli.js).
        $query = $project->todos()->with([
            'comments', 'portal',
            'scheduledRun:id,todo_id,scheduled_task_id,scheduled_for', 'scheduledRun.task:id,title,timezone,active,next_run_at',
        ]);
        if (request('status'))
            $query->where('status', request('status'));
        if (request('portal_id'))
            $query->where('portal_id', request('portal_id'));

        // Admin görünümü: statü grubu KORUNUR ('decision' en başta — kullanıcı
        // aksiyonu bekleyen iş dipte kaybolmasın; sonra open/in_progress/review,
        // en sonda done/closed). Grup içinde SON EKLENEN EN ÜSTTE (created_at DESC,
        // eşitlikte id DESC).
        // Öncelik gruplaması 03.09.2026'da KALDIRILDI (Aydın kararı): eski bir
        // "critical" iş, yeni gönderilen işlerin üstünde asılı kalıyor ve son işleri
        // takip etmeyi zorlaştırıyordu. Runner'ın işleme sırası (TodoApiController)
        // önceliğe göre sıralamaya devam eder — burası yalnız panel görünümüdür.
        $todos = $query
            ->orderByRaw("CASE status WHEN 'decision' THEN 1 WHEN 'open' THEN 2 WHEN 'in_progress' THEN 3 WHEN 'review' THEN 4 WHEN 'done' THEN 5 WHEN 'closed' THEN 6 ELSE 0 END")
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();
        // İş süresi (docs/IS-SURESI.md): kartta işin ölçülen ve faturalanan süresi, süre tahmini ve sahibin kararını
        // bekleyen aşım (paket portalı). Gruplu sorgular; iş başına sorgu yok.
        $ids = $todos->pluck('id');
        $sureler = app(WorkTime::class)->secondsByTodo($ids);
        $faturalar = app(WorkTime::class)->billableByTodo($ids);
        $tahminler = app(EstimateService::class)->latestByTodo($ids);
        $asimlar = app(EstimateService::class)->pendingByTodo($ids);
        // Panel kartı "⏰ Zamanlı" etiketini bu alandan çizer: zamanlı turdan doğmayan işte null.
        $todos->each(function (Todo $todo) use ($sureler, $faturalar, $tahminler, $asimlar) {
            $todo->setAttribute('work_seconds', $sureler[$todo->id] ?? 0);
            $todo->setAttribute('billable_seconds', $faturalar[$todo->id] ?? 0);
            $todo->setAttribute('estimate', $tahminler[$todo->id] ?? null);
            $todo->setAttribute('pending_overrun', $asimlar[$todo->id] ?? null);
            $run = $todo->scheduledRun;
            $gorev = $run?->task;
            $todo->setAttribute('zamanli', $run ? [
                'gorev' => $gorev?->title,
                'an' => $run->scheduled_for?->toIso8601String(),
                'saat_dilimi' => $gorev?->timezone ?: config('zamanli.default_timezone'),
                // Durdurulmuş ya da tek seferlik (bitmiş) görevde sonraki çalışma yok
                'sonraki' => $gorev && $gorev->active ? $gorev->next_run_at?->toIso8601String() : null,
            ] : null);
            $todo->unsetRelation('scheduledRun');
        });

        $stats = [
            'total' => $project->todos()->count(),
            'open' => $project->todos()->where('status', 'open')->count(),
            'in_progress' => $project->todos()->where('status', 'in_progress')->count(),
            'review' => $project->todos()->where('status', 'review')->count(),
            'done' => $project->todos()->where('status', 'done')->count(),
            'closed' => $project->todos()->where('status', 'closed')->count(),
        ];

        // İş kirası (docs/IS-KIRASI.md): son 24 saatte görülen runner'lar — kimlik
        // runner'ın kendi ürettiği rastgele değerdir, yalnız ilk 8 karakteri gösterilir.
        $leases = [
            'enabled' => \App\Services\Leases\LeaseService::enabled(),
            'max_parallel_limit' => (int) config('kira.max_parallel_limit', 50),
            'runners' => $project->runners()
                ->where('last_seen_at', '>=', now()->subDay())
                ->orderByDesc('last_seen_at')
                ->limit(100)
                ->get(['runner_uid', 'engine', 'version', 'last_seen_at'])
                ->map(fn ($r) => [
                    'id' => substr($r->runner_uid, 0, 8),
                    'engine' => $r->engine,
                    'version' => $r->version,
                    'last_seen_at' => $r->last_seen_at?->toIso8601String(),
                ])->values(),
            'active' => \App\Models\TodoAttempt::query()
                ->where('project_id', $project->id)
                ->where('status', \App\Models\TodoAttempt::ACTIVE)
                ->where('lease_expires_at', '>', now())
                ->get(['todo_id', 'runner_uid', 'lease_expires_at'])
                ->map(fn ($a) => [
                    'todo_id' => $a->todo_id,
                    'runner' => substr($a->runner_uid, 0, 8),
                    'lease_expires_at' => $a->lease_expires_at?->toIso8601String(),
                ])->values(),
        ];

        $donem = WorkTime::currentPeriod();
        $work = ['period' => $donem, 'timezone' => WorkTime::TIMEZONE, 'seconds' => app(WorkTime::class)->periodSeconds($project->id, null, $donem),
            'billable_seconds' => app(WorkTime::class)->periodBillable($project->id, null, $donem)];

        return response()->json(['project' => $project, 'todos' => $todos, 'stats' => $stats, 'leases' => $leases, 'work' => $work]);
    }

    public function deleteProject($id): JsonResponse
    {
        $project = $this->userProject($id);

        foreach ($project->todos as $todo) {
            if (!empty($todo->images)) {
                foreach ($todo->images as $image) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($image);
                }
            }
        }
        $todoIds = $project->todos->pluck('id')->all();

        $project->delete();
        // Karar görselleri (özel disk) kayıt silindikten SONRA silinir: veritabanı silmesi başarısız olursa görsel kaybolmaz
        foreach ($todoIds as $todoId) {
            app(\App\Services\Decisions\DecisionImages::class)->deleteAllFor((int) $todoId);
        }
        return response()->json(['success' => true]);
    }

    public function createPortal(Request $request, $projectId): JsonResponse
    {
        $project = $this->userProject($projectId);
        if ($denied = self::promptProjectDenied($project, 'İstem projesinde müşteri portalı açılmaz.')) {
            return $denied;
        }
        $portal = $project->portals()->create(['name' => $request->input('name', 'Yeni Portal')]);
        return response()->json(['success' => true, 'portal' => $portal], 201);
    }

    public function updatePortal(Request $request, $id): JsonResponse
    {
        $portal = ClientPortal::findOrFail($id);
        // Portal'ın projesinin sahibi olduğunu kontrol et
        $project = $this->userProject($portal->project_id);

        // telegram_chat_id buradan YAZILMAZ — portal Telegram'ı kodla bağlanır.
        $data = $request->only(['name']);
        if (isset($data['name'])) {
            $request->validate(['name' => 'required|string|max:255']);
        }
        // Portal bazında "yalnız insan onayı" (26.09.2026). Yalnız proje sahibi
        // (userProject kapısı yukarıda) değiştirir; açıkken bu portalın
        // talepleri approver ajanının kuyruğuna girmez.
        if ($request->has('human_approval')) {
            $request->validate(['human_approval' => 'required|boolean']);
            $data['human_approval'] = $request->boolean('human_approval');
        }
        // Otomatik onay (15.11.2026): açıkken portalın kendi anahtarıyla gelen talep onaylı doğar ve runner'a hemen açılır.
        // İnsan onayıyla birlikte açık olamaz: birini açmak ötekini kapatır; ikisi aynı istekte açık istenirse reddedilir.
        // Yalnız projenin SAHİBİ değiştirir ve yapay zekâ anahtarıyla açılmış portalda açılamaz (aşağıda, kilit altında).
        if ($request->has('auto_approve')) {
            $request->validate(['auto_approve' => 'required|boolean']);
            $data['auto_approve'] = $request->boolean('auto_approve');
        }
        if (($data['auto_approve'] ?? false) && ($data['human_approval'] ?? false)) {
            return response()->json(['message' => 'Otomatik onay ile "yalnız ben onaylarım" birlikte açılamaz.'], 422);
        }
        if ($data['auto_approve'] ?? false) {
            $data['human_approval'] = false;
        }
        if ($data['human_approval'] ?? false) {
            $data['auto_approve'] = false;
        }
        // Paket portalı (docs/IS-SURESI.md bölüm 6): açıkken bu portalın işi önce salt-okur tahmin turundan geçer
        if ($request->has('estimate_required')) {
            $request->validate(['estimate_required' => 'required|boolean']);
            $data['estimate_required'] = $request->boolean('estimate_required');
        }
        // Kilit altında yaz: aynı anda gelen iki açma isteği iki onay bayrağını birden açık bırakmasın. Otomatik onayı
        // (doğrudan ya da "yalnız ben onaylarım" ile dolaylı) DEĞİŞTİREN istek yalnız proje sahibinden gelir: yönetici
        // başkasının runner'ına onaysız iş açtıramaz. Anahtarı yapay zekâ anahtarının bildiği portalda (MCP ile açılmış)
        // açılmaz: öneri/onay kapısı atlanmasın (Astra 15.11.2026).
        $isOwner = (int) $project->created_by === (int) Auth::guard('web')->id();
        $portal = DB::transaction(function () use ($portal, $data, $isOwner) {
            $locked = ClientPortal::query()->whereKey($portal->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('auto_approve', $data) && (bool) $data['auto_approve'] !== (bool) $locked->auto_approve) {
                if (! $isOwner) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json(['message' => 'Otomatik onayı yalnız projenin sahibi değiştirebilir.'], 403));
                }
                if ($data['auto_approve'] && $locked->created_via === 'mcp') {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json(['message' => 'Yapay zekâ anahtarıyla açılmış portalda otomatik onay açılamaz.'], 422));
                }
            }
            $locked->update(array_filter($data, fn($v) => $v !== null));

            return $locked;
        });
        return response()->json(['success' => true, 'portal' => $portal->fresh()]);
    }

    public function deletePortal($id): JsonResponse
    {
        $portal = ClientPortal::findOrFail($id);
        $this->userProject($portal->project_id);
        $portal->delete();
        return response()->json(['success' => true]);
    }

    public function createTodo(Request $request, $projectId): JsonResponse
    {
        $project = $this->userProject($projectId);
        if ($denied = self::promptProjectDenied($project, 'İstem projesinde iş (todo) açılmaz.')) {
            return $denied;
        }

        $request->validate([
            'title' => 'required|string',
            'description' => 'nullable|string',
            'priority' => 'nullable|in:low,medium,high,critical',
            'assigned_agent' => 'nullable|string',
        ]);

        $todo = $project->todos()->create([
            'title' => $request->title,
            'description' => $request->description ?? '',
            'priority' => $request->priority ?? 'medium',
            'status' => 'open',
            'assigned_agent' => $request->assigned_agent,
            'approved' => !$project->requires_approval,
        ]);

        return response()->json(['success' => true, 'todo' => $todo->load('comments')], 201);
    }

    public function updateTodoStatus(Request $request, $id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        // İstem projesinde kalmış bir todo yeniden açılamaz (docs/ISTEM-ISI.md 3.1; silmek serbest)
        if ($denied = self::promptProjectDenied($this->userProject($todo->project_id), 'İstem projesinde iş (todo) değiştirilemez.')) {
            return $denied;
        }
        $todo->update(['status' => $request->input('status')]);
        return response()->json(['success' => true, 'todo' => $todo->fresh(['comments', 'portal'])]);
    }

    public function deleteTodo($id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        $this->userProject($todo->project_id);
        if (!empty($todo->images)) {
            foreach ($todo->images as $image) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($image);
            }
        }
        $todo->delete();
        // Kayıt silindikten SONRA (silme başarısız olursa görsel kaybolmaz)
        app(\App\Services\Decisions\DecisionImages::class)->deleteAllFor((int) $todo->id);
        return response()->json(['success' => true]);
    }

    // İnsan onayı (#6) — panelden bir kullanıcı todo'yu onaylar. requires_approval=true
    // (özellikle human_approval=true) projelerde developer/deployer ajanları yalnız
    // bu onaydan sonra todo'yu görebilir (kod düzeyi onay kapısı, TodoApiController).
    public function approveTodo(Request $request, $id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        // sahiplik kontrolü (başkasının todo'su onaylanamaz); istem projesinde todo onaylanmaz
        if ($denied = self::promptProjectDenied($this->userProject($todo->project_id), 'İstem projesinde iş (todo) değiştirilemez.')) {
            return $denied;
        }

        // Yönetici talimatı onayla BİRLİKTE yazılabilir (prompt düzeltmesi).
        $request->validate(['admin_note' => 'nullable|string|max:10000']);

        $data = [
            'approved' => true,
            'approved_at' => now(),
            'approved_by' => Auth::guard('web')->id(),
        ];

        // Boş/eksik gönderim mevcut notu SİLMEZ — silme yalnız updateTodo'nun işi.
        // (Onay butonu not alanı boşken de basılabilir; eski talimat kaybolmamalı.)
        $note = trim((string) $request->input('admin_note', ''));
        if ($note !== '') {
            $data = array_merge($data, $this->adminNotePayload($note));
        }

        $todo->update($data);
        return response()->json(['success' => true, 'todo' => $todo->fresh()]);
    }

    /**
     * Yönetici talimatını (admin_note) günceller — onaydan SONRA da düzeltilebilir.
     * Boş string/null gönderilirse not silinir (yazar + zaman damgası da temizlenir).
     * Not İÇ nottur: müşteri portalına DÖNMEZ (portal uçlarında gizlenir).
     */
    public function updateTodo(Request $request, $id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        // sahiplik kontrolü; istem projesinde todo güncellenmez
        if ($denied = self::promptProjectDenied($this->userProject($todo->project_id), 'İstem projesinde iş (todo) değiştirilemez.')) {
            return $denied;
        }

        $request->validate(['admin_note' => 'sometimes|nullable|string|max:10000']);

        if (!$request->has('admin_note')) {
            return response()->json(['message' => 'Güncellenecek alan yok.'], 422);
        }

        $todo->update($this->adminNotePayload($request->input('admin_note')));

        return response()->json(['success' => true, 'todo' => $todo->fresh(['comments', 'portal'])]);
    }

    /**
     * admin_note yazma/silme yükünü üretir: dolu not → yazar (Auth id) + zaman
     * damgası; boş not → üç alan da NULL.
     */
    private function adminNotePayload(?string $note): array
    {
        $note = trim((string) $note);

        if ($note === '') {
            return ['admin_note' => null, 'admin_note_by' => null, 'admin_note_at' => null];
        }

        return [
            'admin_note' => $note,
            'admin_note_by' => Auth::guard('web')->id(),
            'admin_note_at' => now(),
        ];
    }

    /**
     * Karar cevabı (panelden) — ajan 'decision' statüsüne düşürdüğü todo için
     * kullanıcı kararını yazar. Portal'sız todo'larda ve override durumunda
     * kullanılır; runner cevabı görünce aynı claude oturumunu sürdürür.
     */
    public function answerDecision(Request $request, $id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        $project = $this->userProject($todo->project_id); // sahiplik kontrolü (yönetici bütün projeler)
        if ($denied = self::promptProjectDenied($project, 'İstem projesinde iş (todo) değiştirilemez.')) {
            return $denied;
        }

        $data = $request->validate(...self::decisionAnswerRules());

        // "Sahip" rolü yalnız projenin GERÇEK sahibine: yönetici başkasının projesinde sahibe yönelen soruyu (ör. yayın
        // onayı) cevaplayamaz, portal sorusunu cevaplayabilir (Astra, 04.11.2026)
        $sahip = $project->effectiveOwner()?->id === Auth::guard('web')->id();
        if ($red = $this->storeDecisionAnswer($todo, $data['answer'], 'admin', (int) $data['decision_version'], $sahip ? DecisionService::TARGET_OWNER : 'admin')) {
            return $red;
        }

        return response()->json(['success' => true, 'todo' => $todo->fresh(['comments', 'portal'])]);
    }

    /**
     * Karar cevabı (müşteri portalından) — YALNIZ token'lı rota.
     * Todo, cevabı veren portala ait DEĞİLSE 404 (başka müşterinin işine
     * karar verilemez).
     */
    public function portalAnswerDecision(Request $request, $clientKey, string $portalToken, $id): JsonResponse
    {
        [$project, $portal, $erisim] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken);

        $todo = $project->todos()->findOrFail($id);
        if ((int) $todo->portal_id !== (int) $portal->id) {
            return response()->json(['message' => 'Bulunamadı'], 404);
        }
        if ($denied = self::promptProjectDenied($project, 'Bu projede talep değiştirilemez.')) {
            return $denied;
        }

        $data = $request->validate(...self::decisionAnswerRules());

        // Kısa erişimle verilen kararın yazarı o kişinin kimliğidir (denetim; yorum müşteriye gitmez).
        if ($red = $this->storeDecisionAnswer($todo, $data['answer'], $erisim !== null ? 'kişi · ' . $erisim->person_ref : ($portal->name ?: 'portal'), (int) $data['decision_version'], DecisionService::TARGET_PORTAL)) {
            return $red;
        }

        // Proje sahibine bilgi — best effort, akışı düşürmez. (Eskiden platform
        // yöneticisine gidiyordu: başka kullanıcıların iş içeriği sızıyordu.) Bildirimi kapalı portalda gitmez (notify_owner).
        app(DecisionTelegram::class)->informOwnerOfPortalAnswer($project, $todo, $portal, $data['answer']);

        // Portal yanıtı — yönetici talimatı müşteriye SIZMAZ.
        return response()->json(['success' => true, 'todo' => self::portalIsi($todo->fresh(['comments']), $portal->show_comments)]);
    }

    /** İşin n'inci görseli (panel): işi panelde gören kullanıcı (sahibi; yönetici her projeyi görür). App\Services\TodoImages */
    public function todoImage($id, $n)
    {
        $todo = Todo::findOrFail($id);
        $this->userProject($todo->project_id);

        return \App\Services\TodoImages::response($todo, (int) $n);
    }

    /** İşin n'inci görseli (portal): yalnız bu portalın işi. Kapalı ya da silinmiş portal, kapanmış kısa erişim → 404. */
    public function portalTodoImage($clientKey, string $portalToken, $id, $n)
    {
        [$project, $portal] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken);
        $todo = $project->todos()->findOrFail($id);
        abort_if((int) $todo->portal_id !== (int) $portal->id, 404);

        return \App\Services\TodoImages::response($todo, (int) $n);
    }

    /** Karar sorusunun n'inci görseli (panel): yalnız işin projesinin sahibi (yönetici de yalnız kendi projesi). */
    public function decisionImage($id, $v, $n)
    {
        $todo = Todo::findOrFail($id);
        $project = Auth::guard('web')->user()->projects()->find($todo->project_id);
        abort_if($project === null, 404);

        return app(\App\Services\Decisions\DecisionImages::class)->response($todo, (int) $v, (int) $n);
    }

    /** Karar sorusunun n'inci görseli (portal): yalnız bu portalın işi ve portala yönelen soru. */
    public function portalDecisionImage($clientKey, string $portalToken, $id, $v, $n)
    {
        [$project, $portal] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken);
        $todo = $project->todos()->findOrFail($id);
        abort_if((int) $todo->portal_id !== (int) $portal->id || DecisionService::target($todo) !== DecisionService::TARGET_PORTAL, 404);

        return app(\App\Services\Decisions\DecisionImages::class)->response($todo, (int) $v, (int) $n);
    }

    /**
     * Panel ve portal karar cevabının kuralı. Sürüm ZORUNLU (04.11.2026): ekran gördüğü sorunun sürümünü göndermezse
     * yenilenmiş soruya eski ekrandan cevap yazılabilirdi. Ekranlar sürümü 28.10.2026'dan beri gönderiyor.
     */
    private static function decisionAnswerRules(): array
    {
        return [
            ['answer' => 'required|string|max:5000', 'decision_version' => 'required|integer|min:0'],
            ['decision_version.required' => 'Soru güncellendi; sayfayı yenileyip yeniden cevaplayın.'],
        ];
    }

    /**
     * Karar cevabını yazar (DecisionService: tek seferlik, satır kilitli; panel, portal ve Telegram aynı yoldan).
     * Statü 'decision' olarak KALIR: runner cevabı okuyup oturumu sürdürünce statüyü kendisi in_progress'e çeker.
     * Dönüş: null = yazıldı; aksi halde hata yanıtı (karar beklemiyor 422, zaten verilmiş ya da soru yenilenmiş 409).
     * Ekran gördüğü sorunun sürümünü gönderir (decision_version): yenilenmiş soruya eski cevap yazılmaz.
     */
    private function storeDecisionAnswer(Todo $todo, string $answer, string $author, int $version, string $by): ?JsonResponse
    {
        [$ok, $kod, $mesaj] = app(DecisionService::class)->answer($todo, $answer, $author, $version, by: $by);
        if ($ok) {
            return null;
        }
        if ($kod === DecisionService::FORBIDDEN) {
            return response()->json(['message' => $mesaj, 'code' => $kod], 403);
        }
        if ($kod === DecisionService::NOT_WAITING) {
            return response()->json(['message' => $mesaj, 'status' => $todo->fresh()?->status], 422);
        }

        return response()->json(['message' => $mesaj, 'code' => $kod], 409);
    }

    /** Sahip paket işine süre tahminini elle yazar ya da düzeltir; tahmin müşteriye karar sorusu olarak gider. */
    public function proposeEstimate(Request $request, $id): JsonResponse
    {
        $todo = Todo::findOrFail($id);
        // sahiplik kontrolü; istem projesinde todo'ya tahmin (ve ardından iş) açılmaz
        if ($denied = self::promptProjectDenied($this->userProject($todo->project_id), 'İstem projesinde iş (todo) değiştirilemez.')) {
            return $denied;
        }
        $data = $request->validate(['minutes' => 'required|integer', 'summary' => 'required|string|max:4000']);

        $estimates = app(EstimateService::class);
        if (! $estimates->required($todo)) {
            return response()->json(['message' => 'Bu iş paket portalından gelmiyor; süre tahmini gerekmez.'], 422);
        }
        $e = $estimates->propose($todo, (int) $data['minutes'], $data['summary'], \App\Models\TodoEstimate::SOURCE_OWNER,
            null, null, Auth::guard('web')->id());

        return response()->json(['success' => true, 'estimate' => $estimates->latestByTodo([$todo->id])[$todo->id] ?? null,
            'todo' => $todo->fresh(['comments', 'portal'])]);
    }

    /** Tavanı aşan süreye sahibin kararı: billed (müşteriye yazılsın) | absorbed (ACR üstlensin). */
    public function decideOverrun(Request $request, $id): JsonResponse
    {
        $estimate = \App\Models\TodoEstimate::findOrFail($id);
        $this->userProject($estimate->project_id); // sahiplik kontrolü
        $data = $request->validate(['decision' => 'required|in:billed,absorbed']);

        [$ok, $mesaj] = app(EstimateService::class)->decideOverrun($estimate, $data['decision'], null, 'panel', Auth::guard('web')->id());

        return response()->json(['success' => $ok, 'message' => $mesaj], $ok ? 200 : 409);
    }

    // --- Orchestrator Management ---
    public function updateProject(Request $request, $id): JsonResponse
    {
        $project = $this->userProject($id);
        $request->validate([
            'requires_approval' => 'sometimes|boolean',
            'human_approval' => 'sometimes|boolean',
            // İş alımı anahtarı (docs/IS-KIRASI.md § 3.7): runner'a iş verilip verilmeyeceğini belirler
            'orchestrator_enabled' => 'sometimes|boolean',
            // İş kirası: proje sahibi kendi projesinde paralel iş sayısını ve katı modu seçer
            'lease_mode' => 'sometimes|in:off,strict',
            'max_parallel' => 'sometimes|integer|min:1|max:' . (int) config('kira.max_parallel_limit', 50),
        ]);
        $project->update($request->only(['name', 'window_name', 'prompt_template', 'orchestrator_enabled', 'description', 'requires_approval', 'human_approval', 'lease_mode', 'max_parallel']));
        return response()->json(['success' => true, 'project' => $project->fresh()]);
    }

    public function toggleOrchestrator($id): JsonResponse
    {
        $project = $this->userProject($id);
        $project->update(['orchestrator_enabled' => !$project->orchestrator_enabled]);
        return response()->json(['success' => true, 'orchestrator_enabled' => $project->orchestrator_enabled]);
    }

    public function orchestratorConfig(Request $request): JsonResponse
    {
        $user = Auth::guard('web')->user();
        $projectId = $request->query('project_id');

        // Runner yapılandırması proje API anahtarlarını taşır → YALNIZ kullanıcının
        // KENDİ projeleri. Yönetici de istisna değildir: aksi halde yöneticinin
        // runner'ı bütün müşterilerin işlerini kendi bilgisayarında çalıştırır ve
        // bütün anahtarlar tek yanıtta toplanırdı.
        if ($projectId) {
            $projects = collect([$user->projects()->findOrFail($projectId)]);
        } else {
            $projects = $user->projects()->where('orchestrator_enabled', true)->get();
        }

        $config = [
            'apis' => [
                [
                    'api_base' => url('/api/dev'),
                    'projects' => $projects->map(fn($p) => [
                        'name' => $p->name,
                        'window_name' => $p->window_name ?: $p->name,
                        'api_key' => $p->api_key,
                        'project_dir' => '',
                        'enabled' => true,
                        // Proje türü (docs/ISTEM-ISI.md 3.1): Config Manager "prompt" gelen projeyi yerelde araçsız
                        // kipe ("mode": "prompt") alır; "code" yerel kipi geri ALMAZ (yalnız kısıtlayıcı yönde otomatik).
                        'kind' => $p->isPromptProject() ? Project::KIND_PROMPT : Project::KIND_CODE,
                    ])->values()->toArray(),
                ]
            ],
        ];
        return response()->json($config);
    }

    // --- Telegram Settings ---
    public function getTelegramSettings(): JsonResponse
    {
        // Platform botunun ayarları (token ucu, webhook adresi) yalnız yöneticinin
        // işidir — kayıtlı her kullanıcıya gösterilmez.
        if (!Auth::guard('web')->user()->isAdmin()) {
            return response()->json(['message' => 'Yetkisiz'], 403);
        }

        return response()->json([
            'bot_token' => config('services.telegram.bot_token') ? '••••••' . substr(config('services.telegram.bot_token'), -6) : null,
            'bot_username' => config('services.telegram.bot_username'),
            'is_configured' => !empty(config('services.telegram.bot_token')),
            'webhook_url' => url('/api/telegram/webhook'),
        ]);
    }

    public function saveTelegramSettings(Request $request): JsonResponse
    {
        // Sadece admin
        $user = Auth::guard('web')->user();
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Yetkisiz'], 403);
        }

        // bot_token/username KESİN format doğrulaması — .env'e satır/değişken
        // enjeksiyonunu (CRLF injection) engeller. Telegram token formatı: 123456:ABC-DEF...
        $request->validate([
            'bot_token' => ['required', 'string', 'regex:/^\d{6,}:[A-Za-z0-9_-]{20,}$/'],
            'bot_username' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_]{1,64}$/'],
        ], [
            'bot_token.regex' => 'Geçersiz bot token formatı.',
            'bot_username.regex' => 'Geçersiz bot kullanıcı adı.',
        ]);
        $token = $request->input('bot_token');
        $username = $request->input('bot_username', '');

        // Webhook secret — yoksa üret. Telegram her güncellemede bu değeri
        // X-Telegram-Bot-Api-Secret-Token header'ı ile gönderir, biz doğrularız.
        $secret = config('services.telegram.webhook_secret') ?: \Illuminate\Support\Str::random(48);

        $envPath = base_path('.env');
        $envContent = file_get_contents($envPath);
        $envContent = $this->setEnvValue($envContent, 'TELEGRAM_BOT_TOKEN', $token);
        $envContent = $this->setEnvValue($envContent, 'TELEGRAM_BOT_USERNAME', $username);
        $envContent = $this->setEnvValue($envContent, 'TELEGRAM_WEBHOOK_SECRET', $secret);
        file_put_contents($envPath, $envContent);

        \Illuminate\Support\Facades\Artisan::call('config:clear');
        config(['services.telegram.bot_token' => $token]);
        config(['services.telegram.bot_username' => $username]);
        config(['services.telegram.webhook_secret' => $secret]);

        $webhookUrl = url('/api/telegram/webhook');
        $result = Http::post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url' => $webhookUrl,
            'secret_token' => $secret,
        ]);

        return response()->json([
            'success' => true,
            'webhook_set' => $result->json('ok', false),
            'webhook_url' => $webhookUrl,
        ]);
    }

    /**
     * .env içeriğinde bir anahtarı güvenli şekilde set eder/ekler.
     * Değer doğrulanmış olsa da preg replacement özel karakterlerine ($, \)
     * karşı literal callback ile yazar.
     */
    private function setEnvValue(string $envContent, string $key, string $value): string
    {
        $line = $key . '=' . $value;
        $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
        if (preg_match($pattern, $envContent)) {
            return preg_replace_callback($pattern, fn() => $line, $envContent, 1);
        }
        return rtrim($envContent, "\n") . "\n" . $line . "\n";
    }

    public function testTelegram(Request $request): JsonResponse
    {
        // getMe / getWebhookInfo platform botunun iç durumunu (bekleyen güncelleme,
        // son hata) döndürür — yalnız yönetici.
        if (!Auth::guard('web')->user()->isAdmin()) {
            return response()->json(['message' => 'Yetkisiz'], 403);
        }

        $token = config('services.telegram.bot_token');
        if (!$token)
            return response()->json(['error' => 'Bot token not configured'], 400);

        $info = Http::get("https://api.telegram.org/bot{$token}/getMe")->json();
        $webhook = Http::get("https://api.telegram.org/bot{$token}/getWebhookInfo")->json();

        return response()->json([
            'bot' => $info['result'] ?? null,
            'webhook' => $webhook['result'] ?? null,
        ]);
    }

    // --- Client Portal API (public) ---
    public function portalData($clientKey, string $portalToken): JsonResponse
    {
        // Portal YALNIZ kişisel bağlantıyla (token) açılır. Token'sız "ana portal"
        // 23.09.2026'da kapatıldı: linkin sonunu silen müşteri projenin BÜTÜN
        // portallarının işlerini görüyordu ve oradan açılan iş portal_id=NULL
        // doğup onay kapısında "güvenilir kaynak" sayılıyordu.
        // Anahtar portalın kendisi (ppk_) ya da kişiye kısa erişim (pak_) olabilir (App\Services\PortalErisimi).
        [$project, $portal, $erisim] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken);

        $todosQuery = $project->todos()->with(['comments'])->where('portal_id', $portal->id);

        $stats = [
            'total' => (clone $todosQuery)->count(),
            // 'decision' de "devam eden" sayılır: iş bitmedi, yalnız top kullanıcıda.
            'open' => (clone $todosQuery)->whereIn('status', ['open', 'in_progress', 'review', 'decision'])->count(),
            'done' => (clone $todosQuery)->whereIn('status', ['done', 'closed'])->count(),
        ];

        // Portal sıralaması: SAF "son eklenen en üstte" — statü grubu YOK.
        // (Eskiden önce FIELD(status,...) ile gruplanıyordu; müşteri yeni açtığı
        //  işi listenin altında bulup kayboldu sanıyordu.)
        // created_at eşitliğinde id ile bozulur: aynı saniyede eklenen todo'larda
        // sıra rastgele kalmasın.
        $todos = $todosQuery
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        // İş süresi (docs/IS-SURESI.md): iş başına toplam ve bu ayın portal toplamı (İstanbul ayı)
        // Müşteriye faturalanan süre gider (paket portalında tahmin turu ve onaysız aşım hariç; diğerinde ölçülenle aynı).
        $workTime = app(WorkTime::class);
        $sureler = $workTime->billableByTodo($todos->pluck('id'));
        $tahminler = app(EstimateService::class)->latestByTodo($todos->pluck('id'));
        $donem = WorkTime::currentPeriod();

        // Müşteriye yalnız sayfanın kullandığı alanlar gider (26.10.2026): yönetici talimatı, onaylayan, ajan, karar
        // oturumu ve portal anahtarları gibi iç alanlar yanıtta yer almaz. Yeni alan gerekiyorsa portalIsi'ne eklenir.
        return response()->json([
            // MCP ile açılan (gömülebilir) portalda projenin iç açıklaması müşteriye gitmez; bağlamı barındıran site verir.
            'project' => $project->only($portal->created_via === 'mcp' ? ['id', 'name'] : ['id', 'name', 'description']),
            'portal' => $portal->only(['id', 'name', 'telegram_linked']),
            'todos' => $todos->map(fn (Todo $todo) => self::portalIsi($todo, $portal->show_comments, $sureler[$todo->id] ?? 0,
                self::portalTahmini($tahminler[$todo->id] ?? null)))->values(),
            'stats' => $stats,
            'work' => ['period' => $donem, 'timezone' => WorkTime::TIMEZONE, 'seconds' => $workTime->periodBillable($project->id, $portal->id, $donem)],
            // Kısa erişimde Telegram bölümü gösterilmez (bağlama portal düzeyidir; kısa erişim bağlayamaz).
            'telegram_bot_username' => $erisim === null ? config('services.telegram.bot_username') : null,
        ]);
    }

    /**
     * Bir işin müşteri portalına giden alanları (portalData, portalCreateTodo ve portalAnswerDecision aynı listeyi
     * kullanır). Yorumlar portalın ayarıyla gider: MCP ile açılan (gömülebilir) portalda ajan ve sistem yorumları
     * müşteriye hiç gönderilmez (show_comments=false; Aydın 26.10.2026: "müşteri ajan yorumlarını görmez").
     */
    private static function portalIsi(Todo $todo, bool $yorumlar = true, ?int $workSeconds = null, array|false|null $estimate = false): array
    {
        // Görselin yolu portala gitmez; sayfa görseli sırasıyla kendi ucundan ister (…/todos/{id}/images/{n}; TodoImages).
        $alanlar = $todo->only(['id', 'title', 'description', 'status', 'priority', 'created_at', 'completed_at',
            'decision_question', 'decision_options', 'decision_answer', 'decision_requested_at', 'decision_answered_at', 'decision_version']);
        // Sahibin cevabı (ör. yayın onayı) portala metin olarak gitmez (Astra, 05.11.2026); cevaplandığı
        // decision_answered_at'tan anlaşılır.
        if (DecisionService::target($todo) === DecisionService::TARGET_OWNER) {
            $alanlar['decision_answer'] = null;
        }

        return $alanlar
            + ['image_count' => count((array) $todo->images)]
            // Kim cevaplar ve sorunun görselleri (yol gizli; görüntüleme portalın kendi ucundan, yalnız portal sorusunda)
            + ['decision_target' => DecisionService::target($todo),
                'decision_images' => DecisionService::target($todo) === DecisionService::TARGET_PORTAL
                    ? \App\Services\Decisions\DecisionImages::summary($todo->decision_images) : []]
            + ['comments' => $yorumlar ? $todo->comments->map(fn ($c) => self::portalYorumu($c->only(['id', 'body', 'author', 'created_at'])))->values() : []]
            // İşin müşteriye yazılan Claw çalışma süresi (saniye; docs/IS-SURESI.md). Liste toplu hesaplar, tek iş yolu burada sorar.
            + ['work_seconds' => $workSeconds ?? (app(WorkTime::class)->billableByTodo([$todo->id])[$todo->id] ?? 0)]
            // Süre tahmini (paket portalı): saniye, tavan ve durum; yoksa null
            + ['estimate' => $estimate !== false ? $estimate
                : self::portalTahmini(app(EstimateService::class)->latestByTodo([$todo->id])[$todo->id] ?? null)];
    }

    /** Sahibin karar cevabı portala metin olarak gitmez (Astra, 05.11.2026): yorum maskelenir. */
    private static function portalYorumu(array $c): array
    {
        if (str_starts_with((string) $c['body'], DecisionService::OWNER_ANSWER_PREFIX)) {
            $c['body'] = DecisionService::OWNER_ANSWER_MASK;
        }

        return $c;
    }

    /** Tahminin müşteriye giden alanları (plan metni soruda zaten var). */
    private static function portalTahmini(?array $e): ?array
    {
        return $e === null ? null : ['seconds' => $e['seconds'], 'cap_seconds' => $e['cap_seconds'], 'status' => $e['status']];
    }

    public function portalCreateTodo(Request $request, $clientKey, string $portalToken): JsonResponse
    {
        // Token ZORUNLU: portal_id her zaman dolu doğar → onay kapısı bu işi
        // hiçbir modda "güvenilir kaynak" (portal_id NULL) sanamaz.
        // Kısa erişimle (pak_) yazılan talep, yazan kişinin kimliğini taşır (portal_person_ref; denetim).
        [$project, $portal, $erisim] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken);
        // İstem projesinde todo yoktur: görsel kaydedilmeden önce açık hata (Todo modeli de reddeder)
        if ($denied = self::promptProjectDenied($project, 'Bu projede talep açılmaz.')) {
            return $denied;
        }

        // Bu uç KİMLİK DOĞRULAMASIZ (yalnız client_key) — yükleme sıkı doğrulanır:
        // boyut/sayı limiti, gerçek raster format kontrolü, SVG/aktif içerik reddi.
        $request->validate([
            'description' => 'nullable|string|max:20000',
            'priority' => 'nullable|in:low,medium,high,critical',
            'images' => 'nullable|array|max:10',
            'images.*' => 'image|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ]);

        $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
        $savedImages = [];

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $savedImages[] = $file->store('todo-images', 'public');
            }
        }

        if ($request->filled('pasted_images')) {
            // Dizi olmayan girdi ("1" gibi) yok sayılır: eskiden array_slice TypeError'la 500 veriyordu (Astra 05.11.2026).
            $girdi = $request->input('pasted_images');
            $pasted = is_string($girdi) ? json_decode($girdi, true) : null;
            $pasted = is_array($pasted) ? $pasted : [];
            foreach (array_slice($pasted, 0, 10) as $base64) {
                if (!is_string($base64) || !preg_match('/^data:image\/(\w+);base64,/', $base64, $m)) {
                    continue;
                }
                $type = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                if (!in_array($type, $allowedExt, true)) {
                    continue; // svg+xml, html vb. aktif içerikleri ele
                }
                $raw = base64_decode(substr($base64, strpos($base64, ',') + 1), true);
                if ($raw === false || strlen($raw) > 5 * 1024 * 1024) {
                    continue;
                }
                // Uzantıya değil, gerçek içeriğe bak: raster görsel değilse reddet
                if (@getimagesizefromstring($raw) === false) {
                    continue;
                }
                $filename = 'todo-images/' . \Illuminate\Support\Str::uuid() . '.' . $type;
                \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $raw);
                $savedImages[] = $filename;
            }
        }

        // Talep kuralı ve sahibe haber tek yerde (Telegram /yeni de aynı yoldan; App\Services\Portal\PortalRequests)
        $requests = app(\App\Services\Portal\PortalRequests::class);
        $todo = $requests->create($project, $portal, (string) $request->input('description', ''), (string) $request->input('priority', 'medium'),
            $savedImages, $erisim?->person_ref, viaPortalToken: $erisim === null);
        if ($todo === null) { // portal bu arada kapatıldı ya da silindi: kaydedilen görseller kalmasın
            foreach ($savedImages as $img) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($img);
            }
            abort(404);
        }
        $requests->notifyOwner($project, $portal, $todo);

        return response()->json(['success' => true, 'todo' => self::portalIsi($todo->load('comments'), $portal->show_comments, 0)], 201);
    }

    /**
     * Portalın Telegram'ı TEK KULLANIMLIK KODLA bağlanır (23.09.2026). Sohbet
     * kimliği artık elle yazılmaz: bağlantıyı bilen biri bildirimleri başka
     * bir sohbete yönlendiremez.
     */
    public function portalLinkTelegram($clientKey, string $portalToken): JsonResponse
    {
        // Portal düzeyi ayar: yalnız portalın kendi anahtarıyla (kısa erişim Telegram bağlayamaz).
        [, $portal] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken, false);

        $username = config('services.telegram.bot_username');
        if (!config('services.telegram.bot_token') || !$username) {
            return response()->json(['message' => 'Telegram bildirimleri şu an kullanılamıyor.'], 409);
        }

        $code = $portal->issueLinkCode();

        return response()->json([
            'bot_username' => $username,
            'deep_link' => "https://t.me/{$username}?start={$code}",
            'expires_at' => $portal->link_code_expires_at->toIso8601String(),
        ]);
    }

    public function portalUnlinkTelegram($clientKey, string $portalToken): JsonResponse
    {
        [, $portal] = PortalErisimi::cozVeyaBulunamadi($clientKey, $portalToken, false);

        $portal->unlinkTelegram();

        return response()->json(['success' => true, 'portal' => $portal->fresh()]);
    }

    /** Proje sahibi portalın Telegram bağını kaldırabilir (bağlamayı müşteri yapar). */
    public function unlinkPortalTelegram($id): JsonResponse
    {
        $portal = ClientPortal::findOrFail($id);
        $this->userProject($portal->project_id);

        $portal->unlinkTelegram();

        return response()->json(['success' => true, 'portal' => $portal->fresh()]);
    }
}
