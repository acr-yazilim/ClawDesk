<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\PromptJobAttempt;
use App\Models\Runner;
use App\Models\Todo;
use App\Models\TodoAttempt;
use App\Services\Decisions\DecisionImages;
use App\Services\Decisions\DecisionService;
use App\Services\Decisions\DecisionTelegram;
use App\Services\Estimates\EstimateService;
use App\Services\Leases\LeaseService;
use App\Services\PromptJobs\PromptJobException;
use App\Services\PromptJobs\PromptJobService;
use App\Services\RunnerClaudeAlert;
use App\Services\RunnerPresence;
use App\Services\ScheduledTasks\AgentReminders;
use App\Services\TodoImages;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

class TodoApiController extends Controller
{
    private ?Project $project = null;

    /**
     * İstek bir İŞ ANAHTARIYLA (dpa_…) geldiyse o deneme (docs/IS-KIRASI.md 3.2).
     * Bu anahtarla ajan yalnız kendi işini görür ve yalnız ona yazar.
     */
    private ?TodoAttempt $attempt = null;

    /**
     * `$promptProjectAllowed`: istem projesinin anahtarı bu uçta geçer mi (docs/ISTEM-ISI.md 3.1). İstem projesinde todo
     * yoktur; yalnız proje bilgisi, nabız ve iş alma (claim) uçları açıktır, öteki her uç 403 `prompt_project` döner.
     */
    private function auth(Request $request, bool $promptProjectAllowed = false): ?Project
    {
        $key = $request->header("X-API-Key");
        if (!$key)
            return null;

        // İstem iş anahtarı (dpi_…) bu ortak kimlikten GEÇMEZ: yalnız kendi denemesinin yenileme, bırakma ve sonuç
        // uçlarına girer (promptAttempt()). Todo API'sinde 401.
        if (str_starts_with($key, PromptJobAttempt::KEY_PREFIX))
            return null;

        $this->attempt = null;
        if (TodoAttempt::isAttemptKey($key)) {
            // Bırakılmış / süresi geçmiş iş anahtarı kimlik doğrulamaz (zombi ajan okuyamaz da)
            $this->attempt = app(LeaseService::class)->attemptForKey($key);
            $project = $this->attempt?->project;
        } else {
            $project = Project::where("api_key", $key)->with("owner")->first();
        }

        // Abonelik kapısı (23.09.2026, Aydın kararı): ücretsiz / süresi dolmuş /
        // engellenmiş kullanıcının runner'ı ajan API'sini kullanamaz. Sahipsiz
        // eski projeler platform işletmecisinindir ve geçer. Reddedilen istek
        // nabız damgası da VURMAZ.
        if ($project && !$this->ownerMayRun($project)) {
            throw new HttpResponseException(response()->json([
                "error" => "subscription_required",
                "message" => "Bu projenin sahibinin aktif aboneliği yok; runner çalıştırılamaz.",
            ], 403));
        }

        // İstem projesinde todo yoktur (docs/ISTEM-ISI.md 3.1): todo, karar, tahmin, zamanlı ve portal uçları kapalı.
        // Varsayılan RET: yeni bir uç açıkça izin vermedikçe istem projesine açılmaz.
        if ($project && !$promptProjectAllowed && $project->isPromptProject()) {
            throw new HttpResponseException(response()->json([
                "error" => "prompt_project",
                "message" => "Bu proje istem projesidir; iş (todo) uçları kapalıdır.",
            ], 403));
        }

        // Nabız: proje anahtarıyla gelen her istek "runner/ajan burada" demektir.
        // Proje bazlı damga (dakikada en çok bir yazma) — bkz. RunnerPresence.
        if ($project) {
            app(RunnerPresence::class)->touch($project);

            // Runner kimliği (yalnız runner'ın kendi ürettiği rastgele değer; makine adı yok)
            $uid = (string) $request->header("X-Runner-Id", "");
            if ($uid !== "" && LeaseService::enabled()) {
                app(LeaseService::class)->touchRunner($project, $uid,
                    $request->header("X-Runner-Engine"), $request->header("X-Runner-Version"));
            }
        }

        return $project;
    }

    /**
     * Kira denetimi — her todo yazımının ORTAK kapısı (LeaseService::writeDenied).
     * İzinliyse null; değilse 409 yanıtı.
     */
    private function denyWrite(Project $p, Todo $t, ?string $newStatus = null): ?JsonResponse
    {
        $denied = app(LeaseService::class)->writeDenied($p, $this->attempt, $t, $newStatus);
        // Paket işi (docs/IS-SURESI.md bölüm 6): müşteri tahmini kabul etmeden iş incelemeye ya da bitişe geçemez
        if (!$denied && in_array($newStatus, ["review", "done"], true) && app(EstimateService::class)->needsEstimate($t)) {
            $denied = [409, "estimate_required", "Bu iş paket işidir: müşteri süre tahminini kabul etmeden bitirilemez. Tahmin turu runner 1.3.10 ile yapılır."];
        }

        return $denied
            ? response()->json(["error" => $denied[1], "message" => $denied[2]], $denied[0])
            : null;
    }

    private function ownerMayRun(Project $project): bool
    {
        $owner = $project->owner;
        if (!$owner) {
            return $project->created_by === null; // sahipsiz eski proje
        }

        return $owner->is_active && $owner->hasActiveSubscription();
    }

    /**
     * Runner iş çekme onay kapısı — index() ve show()'da ortak.
     * human_approval=true → yalnız approved=true görünür (manuel onay şart).
     * aksi halde → approved=true VEYA güvenilir kaynak (portal_id NULL);
     * portal'dan gelen onaysız todo'lar hiçbir modda otomatik işlenmez.
     */
    private function applyApprovalGate($q, Project $p): void
    {
        if ($p->human_approval) {
            $q->where("approved", true);
        } else {
            $q->where(function ($sub) {
                $sub->where("approved", true)->orWhereNull("portal_id");
            });
        }
    }

    /** Bir todo runner'a "alınabilir" görünür mü? (show() kapısı için) */
    private function todoPickable(Todo $t, Project $p): bool
    {
        if ($t->approved)
            return true;
        return !$p->human_approval && $t->portal_id === null;
    }

    public function project(Request $request): JsonResponse
    {
        $p = $this->auth($request, promptProjectAllowed: true);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        return response()->json([
            "project" => [
                "id" => $p->id,
                "name" => $p->name,
                "description" => $p->description,
                "status" => $p->status,
                "requires_approval" => $p->requires_approval
            ],
            "stats" => [
                "total" => $p->todos()->count(),
                "open" => $p->todos()->where("status", "open")->count(),
                "in_progress" => $p->todos()->where("status", "in_progress")->count(),
                // Kullanıcı kararı bekleyen işler — ajan "kaç iş bende değil" bilsin
                "decision" => $p->todos()->where("status", "decision")->count(),
                "done" => $p->todos()->where("status", "done")->count(),
            ]
        ]);
    }

    /**
     * Nabız (heartbeat) — runner "bu makine yaşıyor" der.
     *
     * 23.09.2026'dan beri damgayı auth() vurur (proje bazlı, bkz. RunnerPresence);
     * bu uç yalnız meşgul turlarda da nabız atabilmek için ve eski runner'larla
     * uyum için vardır. Gövdedeki makine adı SAKLANMAZ: eski `machines` tablosu
     * sahipsizdi ve bilgisayar adını tutuyordu (kişisel veri).
     */
    public function heartbeat(Request $request, RunnerClaudeAlert $claudeAlert): JsonResponse
    {
        $p = $this->auth($request, promptProjectAllowed: true);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        // Eski runner'lar machine/os_type gönderir — biçim doğrulanır, SAKLANMAZ.
        // "claude" (runner 1.3.6): Claude ikilisinin durum kodu. Kod listesi kapalı tutulmaz:
        // yeni runner'ın yeni kodu eski sunucuda nabzı 422'ye düşürmesin.
        // "pool_next_open" (runner 1.5.0, isteğe bağlı): bütün Claude kimlikleri beklemedeyken ("havuz_tukendi")
        // en erken açılış anı, epoch saniye. Yalnız biçim ve kaba aralık burada; iletide gösterilip gösterilmeyeceğine
        // RunnerClaudeAlert karar verir.
        $data = $request->validate([
            "machine" => "sometimes|string|max:100",
            "os_type" => "sometimes|string|in:mac,ubuntu,windows",
            "claude" => ["sometimes", "string", "regex:/^[a-z_]{1,40}$/"],
            "pool_next_open" => ["sometimes", "integer", "min:1000000000", "max:4102444800"],
        ]);

        if (isset($data["claude"])) {
            $claudeAlert->report($p, $data["claude"], $request->header("X-Runner-Id"),
                isset($data["pool_next_open"]) ? (int) $data["pool_next_open"] : null);
        }

        return response()->json([
            "ok" => true,
            "server_time" => now()->toDateTimeString(),
        ]);
    }

    /**
     * Zamanlı yönetim: proje sahibine TEK SEFERLİK HATIRLATMA ekler (ör. yayın adımı
     * "Studio'da bitiş ekranını koy"). Runner işi ve yinelenen görev bu yoldan
     * kurulamaz — yalnız panelden. Kurallar: App\Services\ScheduledTasks\AgentReminders.
     */
    public function scheduleReminder(Request $request, AgentReminders $reminders): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);
        if (!config("zamanli.enabled"))
            return response()->json(["error" => "Not found"], 404);

        $data = $request->validate([
            "title" => "required|string|max:200",
            "body" => "nullable|string|max:5000",
            "run_at" => "required|date",
            "timezone" => ["nullable", "string", Rule::in(timezone_identifiers_list())],
        ]);

        [$task, $created] = $reminders->create($p, $data);

        return response()->json([
            "success" => true,
            "created" => $created,
            "task" => [
                "id" => $task->id,
                "kind" => $task->kind,
                "title" => $task->title,
                "run_at" => $task->run_at?->toIso8601String(),
                "next_run_at" => $task->next_run_at?->toIso8601String(),
            ],
        ], $created ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        // İş anahtarıyla bakan ajan YALNIZ kendi işini görür (statü süzgecinden
        // bağımsız: claim işi in_progress yaptığı için "status=open" diyen eski
        // istemler de işini bulur). Karar/onay kuyrukları ona kapalıdır.
        if ($this->attempt) {
            if ($request->boolean("decision_ready") || $request->boolean("pending_approval")) {
                return response()->json(["todos" => []]);
            }
            $own = $this->attempt->todo()->first();
            // Statü süzgeci kendi işine de uygulanır (runner'ın yetim taraması
            // "status=in_progress" sorar; bitmiş işi yetim sanmasın). Tek istisna: eski
            // istemlerin "status=open" sorgusu, claim'in in_progress yaptığı işi bulur.
            $st = $request->input("status");
            $match = $own && ($st === null || $own->status === $st || ($st === "open" && $own->status === "in_progress"));

            return response()->json(["todos" => $this->todoRows($match ? collect([$own]) : collect(), false)]);
        }

        // İş alımı panelden durduruldu (docs/IS-KIRASI.md § 3.7): runner'ın iş çektiği üç sorgu boş
        // döner, eski ve yeni runner oturum açmaz. Diğer listelemeler (statüsüz, review, in_progress)
        // aynen çalışır: ajan araçları ve runner'ın yetim taraması süren işi görmeye devam eder.
        if (!$p->acceptsWork() && ($request->input("status") === "open"
            || $request->boolean("decision_ready") || $request->boolean("pending_approval"))) {
            return response()->json([
                "todos" => [], "locked" => true, "paused" => true,
                "reason" => "Bu projede iş alımı panelden durduruldu.",
            ]);
        }

        // Katı kira modu: iş yalnız claim ile alınır → eski runner iş görmez, boşuna oturum açmaz
        if (LeaseService::enabled() && $p->leaseStrict()
            && ($request->boolean("decision_ready") || $request->input("status") === "open")) {
            return response()->json([
                "todos" => [], "locked" => true, "claim_required" => true,
                "reason" => "Bu projede iş yalnız claim ile alınır (runner 1.3.0 ya da yenisi gerekir).",
            ]);
        }

        $q = $p->todos();
        // Karar alanları YALNIZ decision_ready dalında döner (runner parse eder);
        // diğer listelemelerde yanıt şekli aynen korunur.
        $includeDecision = false;

        // ── Karar kuyruğu (decision_ready=1) — kullanıcı kararını VERMİŞ işler ──
        // Ajan karar noktasına gelince todo 'decision' statüsüne düşer ve iş
        // kullanıcıya gider. Kullanıcı cevabı yazınca runner bu uçtan okuyup
        // AYNI claude oturumunu (decision_session_id) --resume ile sürdürür.
        if ($request->boolean("decision_ready")) {
            // Aktif iş varken resume BAŞLATILMAZ: iki claude oturumu aynı proje
            // dizininde çakışmasın (status=open ile aynı eşzamanlılık sözleşmesi).
            if ($p->todos()->where("status", "in_progress")->exists()) {
                return response()->json(["todos" => [], "locked" => true, "reason" => "Devam eden görev var"]);
            }
            $q->where("status", "decision")->whereNotNull("decision_answer");
            // Onay kapısı burada da geçerli: onaysız portal todo'su karar yoluyla
            // runner'a sızmamalı.
            $this->applyApprovalGate($q, $p);
            // Eski akış tahmin turu yapamaz: tahmini gereken paket işi yalnız claim ile alınır
            EstimateService::excludeNeedingEstimate($q);
            $includeDecision = true;
        }
        // ── Onay kuyruğu (pending_approval=1) — approver ajanının giriş noktası ──
        // "AI onayı" modunun tek anlamı onayı bir insanın değil approver ajanının
        // vermesi. Ajan onaylayacağı todo'yu bir yerden OKUYABİLMELİ; aksi halde
        // portalden gelen her talep süresiz kuyrukta kalır (onay kapısı iş çekmeyi
        // kapatır, onaylayacak ajan da içeriği göremez → kilitlenme).
        // human_approval=true'da bu kuyruk ajana KAPALIDIR: onay yalnız panelden.
        elseif ($request->boolean("pending_approval")) {
            if ($p->human_approval) {
                return response()->json(["todos" => [], "pending_approval" => true]);
            }
            // Onay bekleyen = gate'in engellediği küme: güvenilmez kaynak + onaysız.
            $q->where("approved", false)->whereNotNull("portal_id")
                // ...AMA kapanmış iş kuyruktan DÜŞMELİ. Ajan reddettiği talebi
                // (prompt gereği) onaylamadan closed'a çeker; done olmuş bir işin
                // onayı da anlamsızdır. Statü süzgeci olmadan bu todo'lar kuyrukta
                // SONSUZA DEK kalıyordu: runner her turda "onay bekleyen var" görüp
                // boşuna claude oturumu açıyor ("zaten kapalı" deyip çıkıyor) →
                // kota israfı + round-robin o projeye kilitleniyor.
                ->whereNotIn("status", ["done", "closed"])
                // Portal bazında "yalnız insan onayı" (26.09.2026): bu portalların
                // talepleri ajana HİÇ gösterilmez → runner onay oturumu açmaz;
                // panelde onay bekler. (Otomatik kaynaklı portal — ör. log
                // taraması — bulgu başına milyonlarca token'lık oturum açıyordu.)
                ->whereNotIn("portal_id", ClientPortal::select("id")->where("human_approval", true));
        } else {
            // Concurrency lock: runner iş çekerken (status=open)
            if ($request->input("status") === "open"
                && $p->todos()->where("status", "in_progress")->exists()) {
                return response()->json(["todos" => [], "locked" => true, "reason" => "Devam eden görev var"]);
            }

            // ── Onay kapısı ─────────────────────────────────────────────────
            // Onay modu neyse ona uyulur (kullanıcı talebi): manuel/insan onayı
            // gerekiyorsa admin panelden onaylayana kadar runner ALMAZ.
            //   • human_approval=true  → yalnız approved=true görünür.
            //   • aksi halde           → approved=true VEYA güvenilir kaynak
            //                            (portal_id NULL). Portal'dan gelen
            //                            (kimlik doğrulamasız) onaysız todo'lar
            //                            hiçbir modda otomatik işlenmez —
            //                            panelde "Onay bekliyor" olarak durur.
            // Not: düz "approved=true" KULLANILMAZ; ai modda tüm todo'lar
            // approved=false doğduğu için designer akışını kilitlerdi.
            //
            // Kapı HER listelemede uygulanır, yalnız status=open'da değil:
            // eskiden status'suz bir "GET /todos" gate'i hiç çalıştırmaz ve
            // onaysız todo'nun başlık+açıklamasını sızdırırdı — show()'un
            // 404 kapısını (todoPickable) listeleme üzerinden atlatan yol.
            $this->applyApprovalGate($q, $p);
            if ($request->input("status") === "open") {
                EstimateService::excludeNeedingEstimate($q);
            }
        }

        if ($request->has("status"))
            $q->where("status", $request->status);
        if ($request->has("priority"))
            $q->where("priority", $request->priority);
        if ($request->has("agent"))
            $q->where("assigned_agent", $request->agent);

        // ── Onay kapısı (developer/deployer defense-in-depth) ────────────────
        // developer/deployer ajanları (kod yazan + production'a deploy eden)
        // YALNIZCA approved=true olan todo'ları görebilir. status=open iş
        // çekmesi yukarıda applyApprovalGate ile zaten daha sıkı kapatıldı;
        // bu blok diğer sorgu şekilleri için ek savunma katmanıdır.
        $q->where(function ($sub) {
            $sub->whereNull("assigned_agent")
                ->orWhereNotIn("assigned_agent", ["developer", "deployer"])
                ->orWhere("approved", true);
        });

        // status=open = eski runner'ın iş çekme sorgusu: claim ile aynı iş sırası (öncelik,
        // eski önce). Diğer listelemeler okumak içindir; öncelik + yeni önce sırası korunur.
        if ($request->input("status") === "open") {
            $q->inQueueOrder();
        } else {
            $q->orderByRaw(
                "CASE priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2"
                . " WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 0 END"
            )->orderBy("created_at", "desc");
        }
        $todos = $q->get();

        return response()->json(["todos" => $this->todoRows($todos, $includeDecision)]);
    }

    /** Runner'a dönen todo satırı — listeleme ve claim aynı biçimi kullanır. */
    private function todoRows($todos, bool $includeDecision)
    {
        return $todos->map(function ($t) use ($includeDecision) {
                $row = [
                    "id" => $t->id,
                    "title" => $t->title,
                    "description" => $t->description,
                    "status" => $t->status,
                    "priority" => $t->priority,
                    "assigned_agent" => $t->assigned_agent,
                    "approved" => $t->approved,
                    // Yönetici talimatı — GÜVENİLİR kaynak. Ajan bunu müşterinin
                    // (güvenilmez) description'ının ÜSTÜNDE tutar: talimat isteği
                    // iptal etmez, yönlendirir; çelişen noktada talimat geçerlidir.
                    "admin_note" => $t->admin_note,
                    "created_at" => $t->created_at->toDateTimeString()
                ];

                if ($includeDecision) {
                    $row["decision_session_id"] = $t->decision_session_id;
                    $row["decision_question"] = $t->decision_question;
                    $row["decision_options"] = $t->decision_options;
                    $row["decision_answer"] = $t->decision_answer;
                    $row["decision_answered_at"] = optional($t->decision_answered_at)->toDateTimeString();
                }

                return $row;
            })->values();
    }

    public function show(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $t = $p->todos()->with("comments")->findOrFail($id);

        // Onay kapısı — index()'teki iş-çekme kapısı show()'da da uygulanır;
        // aksi halde id'yi bilen ajan onaylanmamış görev gövdesini doğrudan
        // okuyarak kapıyı atlayabilirdi. Onaysız + alınamaz todo → 404.
        if (!$this->todoPickable($t, $p)) {
            return response()->json(["error" => "Not found"], 404);
        }

        // Görsel yolları kısa ömürlü imzayla gider: runner adresi "/storage/" + yol diye kurar (App\Services\TodoImages)
        return response()->json(["todo" => ["images" => TodoImages::signedPaths($t)] + $t->toArray(), "comments" => $t->comments]);
    }

    public function store(Request $request): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $request->validate([
            "title" => "required|string|max:255",
            "description" => "nullable|string",
            "priority" => "nullable|in:low,medium,high,critical",
            "assigned_agent" => "nullable|in:designer,reviewer,approver,developer,deployer,tester",
            "images" => "nullable|array",
        ]);

        // approved'ı diğer oluşturma yollarıyla (AdminApi/ClientPortal) tutarlı set et:
        // requires_approval=false projelerde otomatik onaylı, aksi halde onay bekler.
        // Aksi halde tester'ın developer'a açtığı bug todo'ları onay kapısında gizli kalırdı.
        $t = $p->todos()->create(array_merge(
            $request->only("title", "description", "priority", "assigned_agent"),
            // Görsel: yalnız bu projenin bir işinde zaten olan yol (imzası atılır); serbest değer yazılmaz
            ["images" => TodoImages::ownedPaths($p, $request->input("images")), "approved" => !$p->requires_approval]
        ));
        return response()->json(["success" => true, "todo" => $t], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $request->validate([
            "title" => "sometimes|string|max:255",
            "description" => "sometimes|nullable|string",
            "priority" => "sometimes|in:low,medium,high,critical",
            "status" => "sometimes|in:open,in_progress,review,done,closed",
            "assigned_agent" => "sometimes|nullable|in:designer,reviewer,approver,developer,deployer,tester",
        ]);

        $t = $p->todos()->findOrFail($id);
        if ($denied = $this->denyWrite($p, $t, $request->input("status"))) {
            return $denied;
        }
        $t->update($request->only("title", "description", "priority", "status", "assigned_agent"));
        return response()->json(["success" => true, "todo" => $t->fresh()]);
    }

    public function updateStatus(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $t = $p->todos()->findOrFail($id);
        $oldStatus = $t->status;
        $newStatus = $request->input("status");
        if ($denied = $this->denyWrite($p, $t, is_string($newStatus) ? $newStatus : null)) {
            return $denied;
        }
        $t->update(["status" => $newStatus]);

        // Telegram bildirimi: done/closed geçişinde
        if (in_array($newStatus, ['done', 'closed']) && $t->portal_id) {
            try {
                $portal = $t->portal()->first();
                $botToken = config('services.telegram.bot_token');
                if ($portal && $portal->isLinked() && $botToken) {
                    $latestComment = $t->comments()->latest()->first();
                    $statusLabel = $newStatus === 'done' ? 'Tamamlandı' : 'Kapatıldı';
                    $message = "🎉 Talebiniz {$statusLabel}!\n\n"
                        . "📌 <b>{$t->title}</b>\n"
                        . "Proje: {$p->name}";
                    if ($latestComment && !empty($latestComment->body)) {
                        $message .= "\n\n💬 <b>Geliştirici Notu:</b>\n{$latestComment->body}";
                    }
                    Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                        'chat_id' => $portal->telegram_chat_id,
                        'text' => $message,
                        'parse_mode' => 'HTML',
                    ]);
                }
            } catch (\Exception $e) {
                // Telegram hatası işlemi durdurmasın
            }
        }

        return response()->json(["success" => true, "status" => $t->status]);
    }

    /**
     * Karar iste — ajan çalışırken karar noktasına geldiğinde işi kullanıcıya
     * geri gönderir ("X istediniz ama Y daha doğru, ister misiniz?").
     *
     * Todo 'decision' statüsüne düşer; ajanın claude oturum kimliği saklanır;
     * kullanıcı cevabı verince runner AYNI oturumu `--resume` ile sürdürür.
     */
    public function requestDecision(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $t = $p->todos()->findOrFail($id);

        // Onay kapısı karar yoluyla ATLANAMAZ: alınamayan todo'ya karar da
        // istenemez (aksi halde ajan onaysız todo'nun gövdesini soru metnine
        // koyup portala/Telegram'a sızdırabilirdi).
        if (!$this->todoPickable($t, $p)) {
            return response()->json(["error" => "Not found"], 404);
        }
        if ($denied = $this->denyWrite($p, $t, "decision")) {
            return $denied;
        }

        $data = $request->validate([
            "question" => "required|string|max:10000",
            "options" => "nullable|array|max:6",
            "options.*" => "string|max:500",
            // DİKKAT: bu değer sonunda bash'te `claude --resume <id>` ARGÜMANI
            // olur. Komut enjeksiyonuna karşı SIKI doğrulanır (yalnız hex + tire).
            "session_id" => ["required", "string", "regex:/^[0-9a-fA-F-]{8,64}$/"],
            // Kim cevaplar (04.11.2026): portal (portalı bağlayan kişi) ya da owner (proje sahibi; ör. yayın onayı R7).
            // Boşsa portal işinde portal, öteki işte sahip.
            "target" => "nullable|in:portal,owner",
            // Sahne/set onayı gibi sorularda sıralı görseller (multipart images[]); türü ve boyutu DecisionImages denetler
            "images" => "nullable|array|max:" . DecisionImages::MAX_COUNT,
            "images.*" => "file",
        ], [
            "session_id.regex" => "Geçersiz oturum kimliği (yalnız UUID biçimi kabul edilir).",
        ]);
        if (($data["target"] ?? null) === DecisionService::TARGET_PORTAL && !$t->portal_id) {
            return response()->json(["error" => "Portalsız işin sorusu portala yöneltilemez (target: owner ya da boş)."], 422);
        }

        // Karar yalnız AKTİF bir işten istenebilir; tamamlanmış/kapatılmış işi
        // ajan yeniden kullanıcıya sallayamaz.
        if (!in_array($t->status, ["open", "in_progress"], true)) {
            return response()->json([
                "error" => "Yalnız open/in_progress durumundaki görev için karar istenebilir.",
                "status" => $t->status,
            ], 422);
        }

        $options = array_values($data["options"] ?? []);

        // Görseller veritabanı işleminden ÖNCE doğrulanır ve özel diske yazılır (işlem içinde dosya aktarımı yok);
        // soru açılamazsa silinir.
        $images = app(DecisionImages::class);
        $stored = $request->hasFile("images") ? $images->storeUploads($t, (array) $request->file("images")) : null;

        // Yeniden sorma senaryosu: eski cevap TEMİZLENİR (aksi halde todo anında "cevaplanmış" görünüp runner yeni
        // soruyu atlardı) ve karar sürümü artar (eski sorunun Telegram düğmeleri geçersiz olur).
        // Durum kilit altında yeniden denetlenir: aynı işe eşzamanlı iki soru aynı sürümü alamaz (04.11.2026).
        try {
            $acildi = app(DecisionService::class)->open($t, $data["question"], $options, $data["session_id"], ["open", "in_progress"],
                $data["target"] ?? null, $stored);
        } catch (\Throwable $e) {
            $images->delete($stored);
            throw $e;
        }
        if (!$acildi) {
            $images->delete($stored);
            return response()->json([
                "error" => "Yalnız open/in_progress durumundaki görev için karar istenebilir.",
                "status" => $t->fresh()?->status,
            ], 422);
        }

        $body = "🤔 Karar gerekiyor:\n\n" . $data["question"];
        if ($options) {
            $body .= "\n\nSeçenekler:\n" . implode("\n", array_map(fn($o) => "• " . $o, $options));
        }
        if ($stored) {
            $body .= "\n\n🖼 " . count($stored) . " görsel";
        }
        if (DecisionService::target($t) === DecisionService::TARGET_OWNER && $t->portal_id) {
            $body .= "\n\n🔒 Bu kararı proje sahibi verir.";
        }
        $t->comments()->create(["body" => $body, "author" => "agent"]);

        // Seçenekli Telegram sorusu (portal sohbeti ya da sahibi; docs/IS-SURESI.md "Karar"). Hata kararı düşürmez.
        app(DecisionTelegram::class)->notifyRequested($p, $t);

        return response()->json([
            "success" => true,
            "status" => $t->status,
            "todo_id" => $t->id,
            "message" => "Karar kullanıcıya iletildi. Cevap gelince aynı oturum --resume ile sürdürülecek.",
            "target" => DecisionService::target($t),
            "images" => count($stored ?? []),
        ]);
    }

    public function addComment(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $body = $request->input("body");
        if (empty($body)) {
            return response()->json(["error" => "body field is required"], 422);
        }

        $t = $p->todos()->findOrFail($id);
        if ($denied = $this->denyWrite($p, $t)) {
            return $denied;
        }
        $c = $t->comments()->create([
            "body" => $body,
            "author" => $request->input("author", "agent")
        ]);
        return response()->json(["success" => true, "comment" => $c]);
    }

    public function approve(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        // İnsan onayı modu (#6): bu projede yalnız panelden bir insan onaylayabilir.
        // AI approver ajanının otomatik /approve çağrısı reddedilir → todo insan
        // onayını bekler (developer/deployer kod düzeyi kapıda gizli kalır).
        if ($p->human_approval) {
            return response()->json([
                "error" => "İnsan onayı gerekli — bu proje yalnız panelden onaylanabilir.",
            ], 403);
        }

        $t = $p->todos()->findOrFail($id);
        if ($denied = $this->denyWrite($p, $t)) {
            return $denied;
        }

        // Aynı kural portal bazında (26.09.2026): kuyrukta gösterilmese de ajan
        // kimliği başka yoldan öğrenip onaylayamasın — ikinci savunma katmanı.
        if ($t->portal_id !== null && ClientPortal::whereKey($t->portal_id)->where("human_approval", true)->exists()) {
            return response()->json([
                "error" => "İnsan onayı gerekli — bu portalın talepleri yalnız panelden onaylanabilir.",
            ], 403);
        }

        $t->update(["approved" => true, "approved_at" => now()]);
        return response()->json(["success" => true]);
    }

    // ── Atomik iş alma / iş kirası (docs/IS-KIRASI.md) ──────────────────────

    /**
     * Runner TEK işi kilitli alır. Proje anahtarı + X-Runner-Id ister. Yanıttaki iş
     * anahtarı (dpa_…) yalnız bir kez verilir; runner bunu ajanın istemindeki
     * {api_key} yerine koyar. Bayrak kapalıyken 404 → runner eski akışa döner.
     */
    public function claim(Request $request, LeaseService $leases): JsonResponse
    {
        $p = $this->auth($request, promptProjectAllowed: true);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);
        // İstem projesi (docs/ISTEM-ISI.md 3.4): iş kirasına GİTMEZ; yalnız araçsız istem işi verir
        if ($p->isPromptProject())
            return $this->claimPrompt($request, $p);
        if (!LeaseService::enabled())
            return response()->json(["error" => "Not found"], 404);
        if ($this->attempt)
            return response()->json(["error" => "project_key_required", "message" => "İş almak için proje anahtarı gerekir."], 403);

        $uid = (string) $request->header("X-Runner-Id", "");
        if (!Runner::validUid($uid)) {
            return response()->json(["error" => "runner_id_required", "message" => "X-Runner-Id başlığı gerekir (16-64 harf/rakam/-/_)."], 422);
        }
        $data = $request->validate(["request_id" => ["nullable", "string", "regex:/^[A-Za-z0-9_-]{8,64}$/"]]);

        // Tahmin turunu yapabilen runner bunu başlıkla bildirir (runner 1.3.10+; docs/IS-SURESI.md bölüm 6)
        $yetenekler = array_map("trim", explode(",", strtolower((string) $request->header("X-Runner-Capabilities", ""))));
        $estimateCapable = in_array((string) config("is_suresi.runner_yetenegi", "estimate"), $yetenekler, true);

        $r = $leases->claim($p, $uid, $data["request_id"] ?? null, $estimateCapable);
        if ($r["reason"] !== "claimed") {
            return response()->json(["claimed" => false, "reason" => $r["reason"]]);
        }

        $attempt = $r["attempt"];
        $todo = $r["todo"]->fresh();
        // Karar alanları (oturum, cevap): karar dönüşünde ve tahmin turunda (müşterinin serbest cevabıyla yeniden tahmin)
        $row = $this->todoRows(collect([$todo]), in_array($attempt->kind, [TodoAttempt::KIND_DECISION, TodoAttempt::KIND_ESTIMATE], true))->first();
        $row["images"] = TodoImages::signedPaths($todo);

        return response()->json(array_filter([
            "claimed" => true,
            "kind" => $attempt->kind,
            "todo" => $row,
            // Tahmin turu: istemi sunucu yazar; runner ajanı yalnız okuma araçlarıyla çalıştırır, son mesajdaki JSON'u
            // POST /todos/{id}/estimate ile gönderir
            "estimate" => $attempt->kind === TodoAttempt::KIND_ESTIMATE ? [
                "prompt" => app(EstimateService::class)->turnPrompt($todo),
                "min_minutes" => (int) config("is_suresi.tahmin_en_az_dakika", 5),
                "max_minutes" => (int) config("is_suresi.tahmin_en_cok_dakika", 2400),
            ] : null,
            "attempt" => [
                "id" => $attempt->id,
                "key" => $r["key"],
                "lease_expires_at" => $attempt->lease_expires_at->toIso8601String(),
                "renew_seconds" => (int) config("kira.renew_seconds", 60),
                // Runner yerel sınırı bundan hesaplar: son BAŞARILI yenilemeden bu yana bu
                // süreye yaklaşınca claude'u durdurur (sunucuda kira düşmüşken zombi çalışmasın)
                "lease_seconds" => (int) config("kira.lease_minutes", 10) * 60,
            ],
        ], fn ($v) => $v !== null));
    }

    /**
     * Tahmin turunun sonucu (docs/IS-SURESI.md bölüm 6). Yalnız İŞ ANAHTARIYLA, yalnız `estimate` türündeki canlı
     * kiranın kendi işine. Runner ajanın son mesajındaki JSON'u gönderir; tahmin müşteriye karar sorusu olarak açılır.
     * Aynı deneme ikinci kez gönderirse ilk tahmin döner.
     */
    public function estimate(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);
        if (!$this->attempt || $this->attempt->kind !== TodoAttempt::KIND_ESTIMATE)
            return response()->json(["error" => "estimate_turn_required", "message" => "Tahmin yalnız tahmin turunun iş anahtarıyla gönderilir."], 403);

        $t = $p->todos()->findOrFail($id);
        if ($denied = $this->denyWrite($p, $t)) {
            return $denied;
        }
        $data = $request->validate([
            "minutes" => "required|integer",
            "summary" => "required|string|max:4000",
            // Müşteri "Evet" deyince bu oturum --resume ile sürdürülür (planı hatırlar); karar ucuyla aynı sıkı doğrulama
            "session_id" => ["required", "string", "regex:/^[0-9a-fA-F-]{8,64}$/"],
        ]);

        $e = app(EstimateService::class)->propose($t, (int) $data["minutes"], $data["summary"], \App\Models\TodoEstimate::SOURCE_AGENT,
            $this->attempt, $data["session_id"]);

        return response()->json(["success" => true, "estimate" => [
            "id" => $e->id, "seconds" => $e->seconds, "cap_seconds" => $e->capSeconds(), "status" => $e->status,
        ]]);
    }

    /** Kira yenileme (iş anahtarıyla). 409 → runner claude'u durdurur. */
    public function renewAttempt(Request $request, LeaseService $leases): JsonResponse
    {
        // İstem iş anahtarı (dpi_…): istem denemesinin kirası (docs/ISTEM-ISI.md 3.4). dpa_ dalı aşağıda aynen.
        if (PromptJobAttempt::isAttemptKey($request->header("X-API-Key")))
            return $this->renewPrompt($request);

        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);
        if (!$this->attempt)
            return response()->json(["error" => "attempt_key_required"], 422);
        if (!$leases->renew($this->attempt))
            return response()->json(["error" => "lease_lost", "message" => "Kira bitti; işi bırak."], 409);

        return response()->json(["ok" => true, "lease_expires_at" => $this->attempt->fresh()->lease_expires_at->toIso8601String()]);
    }

    /** Runner işi bıraktı (iş anahtarıyla). İş bitmeden bırakıldıysa sahibine sorulur. */
    public function releaseAttempt(Request $request, LeaseService $leases): JsonResponse
    {
        // İstem iş anahtarı (dpi_…): istem denemesi sonuçsuz bırakıldı (docs/ISTEM-ISI.md 3.6). dpa_ dalı aşağıda aynen.
        if (PromptJobAttempt::isAttemptKey($request->header("X-API-Key")))
            return $this->releasePrompt($request);

        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);
        if (!$this->attempt)
            return response()->json(["error" => "attempt_key_required"], 422);

        $data = $request->validate(["reason" => ["nullable", "string", "regex:/^[a-z_]{1,32}$/"]]);
        $leases->release($this->attempt, $data["reason"] ?? "done");

        return response()->json(["ok" => true]);
    }

    // ── İstem işi: runner tarafı (docs/ISTEM-ISI.md 3.4–3.6) ────────────────
    // Kurallar tek yerde: App\Services\PromptJobs\PromptJobService. İstem iş anahtarı (dpi_…) yalnız bu bölümün uçlarına
    // girer (yenileme, bırakma, sonuç); todo uçlarında 401 (auth()).

    /**
     * İstem projesinde iş alma. Bayrak (ISTEM_ISLERI) kapalıyken 404. Yalnız `X-Runner-Capabilities` içinde prompt_v1
     * bildiren runner iş alır; bildirmeyen (eski runner) {"claimed": false, "reason": "capability"} alır ve araçlı yola
     * hiç girmez. İçerik (system, message) yalnız bu yanıtta, bir kez gider.
     */
    private function claimPrompt(Request $request, Project $p): JsonResponse
    {
        if (!PromptJobService::enabled())
            return response()->json(["error" => "Not found"], 404);
        if ($this->attempt)
            return response()->json(["error" => "project_key_required", "message" => "İş almak için proje anahtarı gerekir."], 403);

        $uid = (string) $request->header("X-Runner-Id", "");
        if (!Runner::validUid($uid)) {
            return response()->json(["error" => "runner_id_required", "message" => "X-Runner-Id başlığı gerekir (16-64 harf/rakam/-/_)."], 422);
        }
        $data = $request->validate(["request_id" => ["nullable", "string", "regex:/^[A-Za-z0-9_-]{8,64}$/"]]);
        $yetenekler = array_map("trim", explode(",", strtolower((string) $request->header("X-Runner-Capabilities", ""))));
        $capable = in_array((string) config("istem_isleri.runner_capability", "prompt_v1"), $yetenekler, true);

        $r = app(PromptJobService::class)->claim($p, $uid, $data["request_id"] ?? null, $capable,
            $request->header("X-Runner-Engine"), $request->header("X-Runner-Version"));
        $job = $r["job"];
        $attempt = $r["attempt"];
        if ($r["reason"] !== "claimed" || !$job || !$attempt) {
            return response()->json(["claimed" => false, "reason" => $r["reason"] === "claimed" ? "empty" : $r["reason"]]);
        }

        return response()->json([
            "claimed" => true,
            "kind" => "prompt",
            "job" => [
                "id" => $job->id,
                "type" => $job->type,
                "model" => $job->model,
                "effort" => $job->effort,
                "output" => $job->output,
                "system" => $job->system,
                "message" => $job->message,
                "max_result_bytes" => (int) config("istem_isleri.max_result_bytes", 524288),
            ],
            "attempt" => [
                "id" => $attempt->id,
                "key" => $r["key"],
                "lease_expires_at" => $attempt->lease_expires_at->toIso8601String(),
                "renew_seconds" => (int) config("istem_isleri.renew_seconds", 60),
                // Runner yerel sınırı: son BAŞARILI yenilemeden bu yana bu süreye yaklaşınca claude'u durdurur
                "lease_seconds" => (int) config("istem_isleri.lease_minutes", 10) * 60,
                // Kira yenilense bile deneme en çok bu kadar sürer (sunucu sonra yenilemeyi reddeder)
                "max_seconds" => PromptJobAttempt::maxMinutes() * 60,
            ],
        ]);
    }

    /** İstem denemesinin kira yenilemesi (dpi_). 409 lease_lost / attempt_too_long → runner claude'u durdurur. */
    private function renewPrompt(Request $request): JsonResponse
    {
        $attempt = $this->promptAttempt($request, activeOnly: true);
        if (!$attempt)
            return response()->json(["error" => "Unauthorized"], 401);

        try {
            $end = app(PromptJobService::class)->renew($attempt);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }
        $this->promptTouch($attempt);

        return response()->json(["ok" => true, "lease_expires_at" => $end->toIso8601String()]);
    }

    /** İstem denemesi sonuçsuz bırakıldı (dpi_). Neden zorunlu ve yalnız izinli listeden. */
    private function releasePrompt(Request $request): JsonResponse
    {
        $attempt = $this->promptAttempt($request, activeOnly: true);
        if (!$attempt)
            return response()->json(["error" => "Unauthorized"], 401);

        $data = $request->validate(["reason" => ["required", "string", Rule::in(PromptJobAttempt::RELEASE_REASONS)]]);
        try {
            app(PromptJobService::class)->release($attempt, $data["reason"]);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }
        $this->promptTouch($attempt);

        return response()->json(["ok" => true]);
    }

    /**
     * İstem işinin sonucu: POST /prompt-jobs/{id}/result · X-API-Key: dpi_… · gövde {"result": "<modelin son mesajı>",
     * "meta": {"engine", "model", "input_tokens", "output_tokens", "cache_read_tokens", "cache_creation_tokens",
     * "duration_ms", "cost_usd"}}. Yalnız canlı denemenin kendi işine. Tek istisna makbuzdur: sonucu kabul edilmiş deneme
     * aynı sonucu yeniden gönderirse 200 (receipt: true); bu yüzden bu uçta anahtar denemenin durumundan bağımsız çözülür.
     */
    public function promptResult(Request $request, $id): JsonResponse
    {
        if (!PromptJobService::enabled())
            return response()->json(["error" => "Not found"], 404);
        $attempt = $this->promptAttempt($request, activeOnly: false);
        if (!$attempt)
            return response()->json(["error" => "Unauthorized"], 401);

        // Boş metin istek katmanında null'a döner: boş sonuç modelin hatasıdır (invalid_output), eksik alan runner'ın
        if (!$request->has("result"))
            return response()->json(["error" => "result_required", "message" => "result alanı zorunlu."], 422);
        $result = $request->input("result") ?? "";
        if (!is_string($result))
            return response()->json(["error" => "result_must_be_string", "message" => "result metin olmalı (modelin son mesajı)."], 422);
        $meta = $request->input("meta");

        try {
            $r = app(PromptJobService::class)->submitResult($attempt, (int) $id, $result, is_array($meta) ? $meta : []);
        } catch (PromptJobException $e) {
            return $e->toResponse();
        }
        // Makbuz yeni bir iş değildir: nabız yalnız kabul edilen teslimde
        if (!$r["receipt"]) {
            $this->promptTouch($attempt);
        }

        return response()->json(["ok" => true, "job_id" => (int) $id, "status" => $r["status"], "receipt" => $r["receipt"]]);
    }

    /**
     * İstem iş anahtarından (dpi_…) denemeyi çözer — ayrı yardımcı: auth() bu anahtarı hiçbir uçta kabul etmez.
     * `$activeOnly`: yenileme ve bırakmada yalnız `active` deneme (bitmiş deneme anahtarı geçmez); sonuç ucunda her durum
     * (makbuz ve 409 için). Abonelik kapısı proje anahtarıyla aynıdır. Yan etki YOK: nabız ve runner kaydı yalnız başarılı
     * işlemden sonra yazılır (promptTouch); bitmiş ya da reddedilen anahtar iz bırakmaz.
     */
    private function promptAttempt(Request $request, bool $activeOnly): ?PromptJobAttempt
    {
        $key = (string) $request->header("X-API-Key", "");
        if (!PromptJobService::enabled() || !PromptJobAttempt::isAttemptKey($key))
            return null;

        $attempt = PromptJobAttempt::query()
            ->where("key_hash", PromptJobAttempt::hashKey($key))
            ->when($activeOnly, fn ($q) => $q->where("status", PromptJobAttempt::ACTIVE))
            ->with("project.owner")
            ->first();
        $project = $attempt?->project;
        if (!$project)
            return null;

        if (!$this->ownerMayRun($project)) {
            throw new HttpResponseException(response()->json([
                "error" => "subscription_required",
                "message" => "Bu projenin sahibinin aktif aboneliği yok; runner çalıştırılamaz.",
            ], 403));
        }

        return $attempt;
    }

    /**
     * Başarılı istem işleminden (canlı denemenin yenilemesi, bırakması ya da kabul edilen sonucu) sonra nabız. Runner
     * kaydı isteğin başlığından değil denemenin KENDİ runner kimliğinden yazılır: anahtarı ele geçiren yabancı bir runner
     * kaydı üretemez.
     */
    private function promptTouch(PromptJobAttempt $attempt): void
    {
        $project = $attempt->project;
        if (!$project)
            return;

        app(RunnerPresence::class)->touch($project);
        if (LeaseService::enabled()) {
            app(LeaseService::class)->touchRunner($project, (string) $attempt->runner_uid, $attempt->engine, $attempt->runner_version);
        }
    }

    public function portals(Request $request): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        return response()->json([
            "portals" => $p->portals->map(fn($portal) => [
                "id" => $portal->id,
                "name" => $portal->name,
                "token" => $portal->token,
                "is_active" => $portal->is_active,
                "todos_count" => $portal->todos()->count(),
                "created_at" => $portal->created_at->toDateTimeString(),
            ])
        ]);
    }

    public function createPortal(Request $request): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $portal = $p->portals()->create(["name" => $request->input("name", "New Portal")]);
        return response()->json(["success" => true, "portal" => $portal], 201);
    }

    public function deletePortal(Request $request, $id): JsonResponse
    {
        $p = $this->auth($request);
        if (!$p)
            return response()->json(["error" => "Unauthorized"], 401);

        $portal = $p->portals()->findOrFail($id);
        $portal->delete();
        return response()->json(["success" => true]);
    }
}
