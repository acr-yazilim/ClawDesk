<?php
use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\TodoApiController;
use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Controllers\Api\DownloadController;
use App\Http\Controllers\Api\NotificationSettingsController;
use App\Http\Controllers\Api\ScheduledTaskController;
use App\Http\Controllers\Api\AiKeyController;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Agent Todo API (X-API-Key auth)
Route::prefix("dev")->middleware(["throttle:dev-api"])->group(function () {
    Route::get("/project", [TodoApiController::class, "project"]);
    Route::get("/todos", [TodoApiController::class, "index"]);
    Route::get("/todos/{id}", [TodoApiController::class, "show"]);
    Route::post("/todos", [TodoApiController::class, "store"]);
    Route::match(["PUT", "PATCH", "POST"], "/todos/{id}/update", [TodoApiController::class, "update"]);
    Route::match(["PUT", "PATCH", "POST"], "/todos/{id}/status", [TodoApiController::class, "updateStatus"]);
    Route::match(["GET", "POST"], "/todos/{id}/comment", [TodoApiController::class, "addComment"]);
    Route::match(["GET", "POST"], "/todos/{id}/comments", [TodoApiController::class, "addComment"]);
    Route::post("/todos/{id}/approve", [TodoApiController::class, "approve"]);
    // Karar iste — ajan karar noktasında işi kullanıcıya geri gönderir
    Route::post("/todos/{id}/decision", [TodoApiController::class, "requestDecision"]);
    // Tahmin turunun sonucu — yalnız tahmin turunun iş anahtarıyla (docs/IS-SURESI.md bölüm 6)
    Route::post("/todos/{id}/estimate", [TodoApiController::class, "estimate"]);
    // Nabız — runner "yaşıyorum" der; sunucudaki runner:watchdog bunu izler
    Route::post("/heartbeat", [TodoApiController::class, "heartbeat"]);
    // Atomik iş alma / iş kirası (docs/IS-KIRASI.md) — bayrak RUNNER_KIRA kapalıyken claim 404
    Route::post("/claim", [TodoApiController::class, "claim"]);
    Route::post("/attempts/renew", [TodoApiController::class, "renewAttempt"]);
    Route::post("/attempts/release", [TodoApiController::class, "releaseAttempt"]);
    // İstem işinin sonucu — yalnız istem iş anahtarıyla (dpi_…; docs/ISTEM-ISI.md 3.5) · bayrak ISTEM_ISLERI
    Route::post("/prompt-jobs/{id}/result", [TodoApiController::class, "promptResult"])->whereNumber("id");
    // Zamanlı yönetim: yalnız tek seferlik hatırlatma (docs/ZAMANLI-YONETIM.md 5.3)
    Route::post("/schedules", [TodoApiController::class, "scheduleReminder"]);
    Route::get("/portals", [TodoApiController::class, "portals"]);
    Route::post("/portals", [TodoApiController::class, "createPortal"]);
    Route::delete("/portals/{id}", [TodoApiController::class, "deletePortal"]);
});

// Oturum süresi kancası (Claude Code / Codex; docs/IS-SURESI.md bölüm 7): Bearer dak_… + worktime.write · bayrak OTURUM_SURESI
Route::post('/sure/olaylar', \App\Http\Controllers\Api\AgentEventController::class)
    ->middleware(['throttle:120,1', \App\Http\Middleware\AuthenticateAiKey::class]);

// İstem işi — istemci uçları (docs/ISTEM-ISI.md 3.2): Bearer dak_… + prompt_jobs yetkisi · bayrak ISTEM_ISLERI (kapalıyken
// kimlik denetiminden önce 404) · sayaç istem-isleri (anahtar başına 120/dk; satır içi sınırla paylaşılmaz).
// Runner tarafı /api/dev altında: claim, attempts/renew|release, prompt-jobs/{id}/result.
Route::prefix('istem/isler')
    ->middleware([\App\Http\Middleware\IstemIsleriAcik::class, 'throttle:istem-ip', 'throttle:istem-isleri', \App\Http\Middleware\AuthenticateAiKey::class])
    ->group(function () {
        Route::post('/', [\App\Http\Controllers\Api\PromptJobController::class, 'store']);
        Route::get('/', [\App\Http\Controllers\Api\PromptJobController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\PromptJobController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/ack', [\App\Http\Controllers\Api\PromptJobController::class, 'ack'])->whereNumber('id');
        Route::post('/{id}/iptal', [\App\Http\Controllers\Api\PromptJobController::class, 'cancel'])->whereNumber('id');
    });

// Telegram Bot Webhook
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle'])->middleware('throttle:telegram-webhook');

// Admin Panel API (uses web session auth)
Route::prefix("admin")->middleware("web")->group(function () {
    Route::post("/login", [AdminAuthController::class, "login"])->middleware("throttle:login");
    Route::post("/register", [AdminAuthController::class, "register"])->middleware("throttle:register");
    Route::post("/logout", [AdminAuthController::class, "logout"]);
    Route::get("/user", [AdminAuthController::class, "user"])->middleware("auth:web");

    Route::middleware("auth:web")->group(function () {
        Route::get("/projects", [AdminApiController::class, "projects"]);
        Route::post("/projects", [AdminApiController::class, "createProject"]);
        Route::get("/projects/{id}", [AdminApiController::class, "project"]);
        Route::delete("/projects/{id}", [AdminApiController::class, "deleteProject"]);
        Route::post("/projects/{id}/portals", [AdminApiController::class, "createPortal"]);
        Route::put("/portals/{id}", [AdminApiController::class, "updatePortal"]);
        Route::delete("/portals/{id}", [AdminApiController::class, "deletePortal"]);
        Route::delete("/portals/{id}/telegram", [AdminApiController::class, "unlinkPortalTelegram"]);
        Route::post("/projects/{id}/todos", [AdminApiController::class, "createTodo"]);
        Route::post("/todos/{id}/status", [AdminApiController::class, "updateTodoStatus"]);
        Route::post("/todos/{id}/approve", [AdminApiController::class, "approveTodo"]);
        // Yönetici talimatı (admin_note) — onaydan sonra da düzeltilebilsin
        Route::post("/todos/{id}/update", [AdminApiController::class, "updateTodo"]);
        // Karar cevabı (panelden) — portalsız todo'lar ve override için
        Route::post("/todos/{id}/decision", [AdminApiController::class, "answerDecision"]);
        // Karar sorusunun görseli (sahne/set onayı; özel disk, yalnız sorunun güncel listesi)
        Route::get("/todos/{id}/decision-images/{v}/{n}", [AdminApiController::class, "decisionImage"])->whereNumber(["id", "v", "n"]);
        // İşin görseli (todos.images): panel oturumuyla; imzasız /storage bağlantısı kapalıdır (App\Services\TodoImages)
        Route::get("/todos/{id}/images/{n}", [AdminApiController::class, "todoImage"])->whereNumber(["id", "n"]);
        // Süre tahmini (paket portalı): sahip tahmini elle yazar/düzeltir; tavanı aşan süreye karar verir (docs/IS-SURESI.md bölüm 6)
        Route::post("/todos/{id}/estimate", [AdminApiController::class, "proposeEstimate"]);
        Route::post("/estimates/{id}/overrun", [AdminApiController::class, "decideOverrun"]);
        Route::delete("/todos/{id}", [AdminApiController::class, "deleteTodo"]);

        // Kullanıcının KENDİ bildirim ayarları + runner durumu (genel kullanım, 23.09.2026)
        Route::get("/me/notifications", [NotificationSettingsController::class, "show"]);
        Route::put("/me/notifications", [NotificationSettingsController::class, "update"]);
        Route::middleware("throttle:telegram-link")->group(function () {
            Route::post("/me/telegram/link", [NotificationSettingsController::class, "linkPlatform"]);
            Route::post("/me/telegram/own-bot", [NotificationSettingsController::class, "saveOwnBot"]);
            Route::post("/me/telegram/own-bot/verify", [NotificationSettingsController::class, "verifyOwnBot"]);
            Route::post("/me/telegram/test", [NotificationSettingsController::class, "test"]);
        });
        Route::delete("/me/telegram", [NotificationSettingsController::class, "unlink"]);

        // Zamanlı yönetim (docs/ZAMANLI-YONETIM.md) — kullanıcının kendi görevleri; bayrak kapalıysa 404
        Route::get("/schedules", [ScheduledTaskController::class, "index"]);
        Route::post("/schedules", [ScheduledTaskController::class, "store"]);
        Route::put("/schedules/{id}", [ScheduledTaskController::class, "update"])->whereNumber("id");
        Route::delete("/schedules/{id}", [ScheduledTaskController::class, "destroy"])->whereNumber("id");
        Route::post("/schedules/{id}/run-now", [ScheduledTaskController::class, "runNow"])->whereNumber("id");
        Route::get("/schedules/{id}/runs", [ScheduledTaskController::class, "runs"])->whereNumber("id");
        Route::get("/schedule-runs/{id}", [ScheduledTaskController::class, "showRun"])->whereNumber("id");
        Route::post("/schedule-runs/{id}/action", [ScheduledTaskController::class, "runAction"])->whereNumber("id");

        // Yapay zekâ anahtarları ve önerileri (docs/MCP.md) — kullanıcının kendileri; bayrak (MCP_AI) kapalıysa 404
        Route::get("/ai/scopes", [AiKeyController::class, "scopes"]);
        Route::get("/ai/keys", [AiKeyController::class, "index"]);
        Route::post("/ai/keys", [AiKeyController::class, "store"])->middleware("throttle:login");
        Route::delete("/ai/keys/{id}", [AiKeyController::class, "destroy"])->whereNumber("id");
        Route::get("/ai/proposals", [AiKeyController::class, "proposals"]);
        Route::post("/ai/proposals/{id}/decide", [AiKeyController::class, "decide"])->whereNumber("id");

        // Telegram Settings (platform botu — yalnız yönetici)
        Route::get("/telegram", [AdminApiController::class, "getTelegramSettings"]);
        Route::post("/telegram", [AdminApiController::class, "saveTelegramSettings"]);
        Route::get("/telegram/test", [AdminApiController::class, "testTelegram"]);

        // Orchestrator — otonom ajan çalıştırma PREMIUM özelliktir: abonelik kapısı arkasında.
        // (Adminler + aktif aboneler geçer; updateProject billing-dışı alanlar için açık kalır.)
        Route::put("/projects/{id}", [AdminApiController::class, "updateProject"]);
        Route::post("/projects/{id}/orchestrator", [AdminApiController::class, "toggleOrchestrator"])->middleware("subscription");
        Route::get("/orchestrator/config", [AdminApiController::class, "orchestratorConfig"])->middleware("subscription");
    });
});

// Downloads API
Route::prefix("downloads")->middleware("web")->group(function () {
    Route::get("/", [DownloadController::class, "index"]);
    Route::get("/{platform}", [DownloadController::class, "download"])->middleware("auth:web");
    Route::get("/{platform}/file", [DownloadController::class, "serveFile"])->middleware("auth:web");
});

// Client Portal API (public — client_key/token ile korunur, throttle ile abuse engellenir)
Route::prefix("portal")->middleware("throttle:portal")->group(function () {
    // Token'sız ana portal (/{clientKey}) 23.09.2026'da KAPATILDI — her müşteri
    // yalnız kendi kişisel portal bağlantısıyla (/p/{portalToken}) girer.
    Route::get("/{clientKey}/p/{portalToken}", [AdminApiController::class, "portalData"]);
    Route::post("/{clientKey}/p/{portalToken}/todos", [AdminApiController::class, "portalCreateTodo"]);
    // Telegram bağlama tek kullanımlık kodla (sohbet kimliği elle yazılmaz)
    Route::post("/{clientKey}/p/{portalToken}/telegram/link", [AdminApiController::class, "portalLinkTelegram"]);
    Route::delete("/{clientKey}/p/{portalToken}/telegram", [AdminApiController::class, "portalUnlinkTelegram"]);
    // Karar cevabı — YALNIZ token'lı portal rotası. Ana portal (/{clientKey})
    // karşılığı BİLEREK açılmadı: karar, işi açan portalın sahibinindir.
    Route::post("/{clientKey}/p/{portalToken}/todos/{id}/decision", [AdminApiController::class, "portalAnswerDecision"]);
    // Karar sorusunun görseli — yalnız bu portalın işi ve portala yönelen soru
    Route::get("/{clientKey}/p/{portalToken}/todos/{id}/decision-images/{v}/{n}", [AdminApiController::class, "portalDecisionImage"])->whereNumber(["id", "v", "n"]);
});

// Portal işinin görseli — yalnız bu portalın işi; portal kapanınca ya da silinince açılmaz (App\Services\TodoImages).
// Ayrı hız sınırı: bir sayfa çok görsel ister; görseller portalın talep yazma payını (throttle:portal) tüketmez.
Route::get("/portal/{clientKey}/p/{portalToken}/todos/{id}/images/{n}", [AdminApiController::class, "portalTodoImage"])
    ->whereNumber(["id", "n"])->middleware("throttle:portal-gorsel");

// MCP (yapay zekâ istemcileri; docs/MCP.md): POST /api/mcp · Authorization: Bearer dak_… · bayrak MCP_AI
Mcp::web('/mcp', \App\Mcp\Servers\ClawServer::class)->middleware([\App\Http\Middleware\AuthenticateAiKey::class]);
