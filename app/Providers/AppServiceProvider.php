<?php

namespace App\Providers;

use App\Models\AiKey;
use App\Models\Project;
use App\Models\PromptJobAttempt;
use App\Models\Runner;
use App\Models\TodoAttempt;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * İstek sınırlayıcılar — HER ROTA GRUBUNA AYRI SAYAÇ.
     *
     * SORUN (17.08.2026, canlı): rotalarda satır içi `throttle:N,1` kullanılıyordu.
     * Bu biçimde sayaç anahtarı yalnız `sha1(domain|ip)`dir (ThrottleRequests
     * ::resolveRequestSignature) ve prefix boş olduğu için TÜM gruplar aynı
     * anahtarı paylaşır: runner bu Mac'ten her turda /api/dev'e onlarca istek
     * atınca panel girişi (10/dk) daha ilk denemede "Too many attempts" veriyordu.
     *
     * ÇÖZÜM: adlandırılmış limiter (`throttle:<ad>`). Laravel adlandırılmış
     * limiter'da anahtarı `md5($limiterAdı . $limit->key)` olarak üretir
     * (ThrottleRequests::handleRequestUsingNamedLimiter) → gruplar birbirinin
     * sayacını GÖREMEZ. Ayrıca anahtar serbestleştiği için giriş denemelerini
     * kişiye, ajan API'sini de API anahtarına bağlayabiliyoruz.
     *
     * SINIR DEĞERLERİ DEĞİŞMEDİ (yalnız sayaçlar ayrıldı); tek ekleme, giriş
     * için IP tavanı — aşağıda gerekçesi var.
     */
    private function configureRateLimiting(): void
    {
        // ── Panel girişi ────────────────────────────────────────────────────
        // İKİ limit birlikte çalışır:
        //   1) 10/dk  ip + e-posta  → yanlış şifre denemesi KİŞİYE özgü kalır;
        //      aynı ofisten/IP'den giren başka bir kullanıcı cezalandırılmaz.
        //   2) 30/dk  yalnız ip     → brute-force koruması ZAYIFLAMASIN: saldırgan
        //      e-postayı değiştirerek 1. limiti atlayamasın (kullanıcı adı
        //      sayımı / parola püskürtme saldırısı).
        // Limitlerden biri dolduğunda istek sayılmaz (ThrottleRequests önce
        // tooManyAttempts'e bakar, sonra hit eder) → dolu limit diğerini şişirmez.
        RateLimiter::for('login', function (Request $request) {
            $ip = (string) $request->ip();
            // E-posta kullanıcı verisidir: normalize edilip HASH'lenir (anahtar
            // cache'te ve log'da düz e-posta taşımasın).
            $email = sha1(Str::lower(trim((string) $request->input('email'))));

            return [
                Limit::perMinute(10)->by('login|' . $ip . '|' . $email),
                Limit::perMinute(30)->by('login-ip|' . $ip),
            ];
        });

        // ── Kayıt ───────────────────────────────────────────────────────────
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by('register|' . $request->ip());
        });

        // ── Ajan Todo API'si (/api/dev) ─────────────────────────────────────
        // Anahtar = API anahtarı: runner ile panel kullanıcısı aynı IP'de olsa
        // bile birbirini boğmaz; birden çok proje anahtarı kendi kotasında akar.
        //
        // DİKKAT — anahtar DOĞRULANIR: ham başlığa körlemesine kova açmak
        // saldırganın her istekte rastgele bir X-API-Key üreterek sınırsız kova
        // açmasına izin verirdi (eskiden /api/dev tümüyle 120/dk/IP idi; bu bir
        // GERİLEME olurdu). Geçersiz/eksik anahtar → IP kovası: eski koruma
        // birebir korunur. Sorgu `projects.api_key` UNIQUE index'i üzerinden
        // gider ve denetleyici (TodoApiController::auth) zaten aynı aramayı
        // yapıyor — yeni bir tarama yükü doğmaz.
        RateLimiter::for('dev-api', function (Request $request) {
            $bucket = $this->devApiBucket((string) $request->header('X-API-Key'));
            if ($bucket === null) {
                return Limit::perMinute(120)->by('dev-api|ip:' . $request->ip());
            }

            // Yüzlerce runner aynı proje anahtarını paylaşabilir (docs/IS-KIRASI.md 3.4):
            // geçerli X-Runner-Id gelince her runner kendi 120/dk kovasında akar; anahtarın
            // toplamı yine 2000/dk tavanla sınırlı (kimlik çevirerek sınırsız kova açılamaz).
            $uid = (string) $request->header('X-Runner-Id');
            if (str_starts_with($bucket, 'dev-api|k:') && Runner::validUid($uid)) {
                return [
                    Limit::perMinute(120)->by($bucket . '|r:' . sha1($uid)),
                    Limit::perMinute(2000)->by($bucket . '|tavan'),
                ];
            }

            return Limit::perMinute(120)->by($bucket);
        });

        // ── İstem işi istemci uçları (/api/istem; docs/ISTEM-ISI.md 3.2) ─────
        // Kova yapay zeka anahtarına göre: aynı IP'deki başka satır içi sınırla (ör. /api/sure/olaylar) ve
        // başka anahtarlarla paylaşılmaz. Geçersiz ya da iptal edilmiş anahtar IP kovasına düşer (kova açma sömürüsü yok).
        // Veritabanından ÖNCE IP kovası (Astra, 2. tur): sahte anahtar seli anahtar sorgusuna ulaşmadan durur.
        RateLimiter::for('istem-ip', function (Request $request) {
            return Limit::perMinute(300)->by('istem-ip|' . $request->ip());
        });

        RateLimiter::for('istem-isleri', function (Request $request) {
            $id = $this->istemKeyId((string) $request->bearerToken());

            return Limit::perMinute(120)->by($id !== null ? 'istem|k:' . $id : 'istem|ip:' . $request->ip());
        });

        // ── Telegram bağlama / deneme (kullanıcı başına) ────────────────────
        // Bu uçlar Telegram'a dışarı istek atar (getMe/getUpdates/sendMessage);
        // kullanıcı başına sınırlanır, başka uçların sayacını paylaşmaz.
        RateLimiter::for('telegram-link', function (Request $request) {
            $who = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(10)->by('telegram-link|' . ($who ? 'u:' . $who : 'ip:' . $request->ip()));
        });

        // ── Müşteri portalı (public) ────────────────────────────────────────
        // ip + clientKey: bir müşterinin portalına yüklenen trafik başka bir
        // müşterinin portalını kilitlemesin.
        RateLimiter::for('portal', function (Request $request) {
            $clientKey = (string) $request->route('clientKey');

            return Limit::perMinute(30)->by('portal|' . $request->ip() . '|' . sha1($clientKey));
        });

        // Portal işinin görselleri: sayfa başına çok istek gelir; talep yazma payından ayrı sayılır.
        RateLimiter::for('portal-gorsel', function (Request $request) {
            return Limit::perMinute(300)->by('portal-gorsel|' . $request->ip() . '|' . sha1((string) $request->route('clientKey')));
        });

        // Runner'ın imzalı görsel yolu (/storage/…): adres başına tavan; geçerli bir bağlantı da sınırsız indirilemez.
        RateLimiter::for('gorsel-imzali', function (Request $request) {
            return Limit::perMinute(300)->by('gorsel-imzali|' . $request->ip());
        });

        // ── Telegram webhook (sunucudan sunucuya) ───────────────────────────
        RateLimiter::for('telegram-webhook', function (Request $request) {
            return Limit::perMinute(60)->by('telegram-webhook|' . $request->ip());
        });
    }

    /**
     * /api/dev için kova adı: anahtar GERÇEK bir projeye aitse ona özel kova,
     * değilse null (çağıran IP kovasına düşer).
     * Veritabanına ulaşılamazsa da null → dar kovaya düşülür (fail-closed).
     */
    private function devApiBucket(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        try {
            // İstem iş anahtarı (dpi_…; docs/ISTEM-ISI.md 3.4): denemenin kendi kovası, iş anahtarıyla aynı kural
            if (PromptJobAttempt::isAttemptKey($key)) {
                $id = PromptJobAttempt::where('key_hash', PromptJobAttempt::hashKey($key))->value('id');

                return $id ? 'dev-api|p:' . $id : null;
            }
            // İş anahtarı (dpa_…): denemenin kendi kovası
            if (TodoAttempt::isAttemptKey($key)) {
                $id = TodoAttempt::where('key_hash', TodoAttempt::hashKey($key))->value('id');

                return $id ? 'dev-api|a:' . $id : null;
            }
            $gecerli = Project::where('api_key', $key)->exists();
        } catch (\Throwable $e) {
            return null;
        }

        return $gecerli ? 'dev-api|k:' . sha1($key) : null;
    }

    /**
     * /api/istem kovası için yapay zeka anahtarının kimliği: dak_ biçiminde, özeti kayıtlı, iptal edilmemiş ve süresi
     * dolmamışsa; değilse null (çağıran IP kovasına düşer). Veritabanına ulaşılamazsa da null.
     */
    private function istemKeyId(string $token): ?int
    {
        if (! str_starts_with($token, AiKey::PREFIX) || strlen($token) < 20) {
            return null;
        }

        try {
            $id = AiKey::query()
                ->where('token_hash', AiKey::hashOf($token))
                ->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->value('id');
        } catch (\Throwable $e) {
            return null;
        }

        return $id !== null ? (int) $id : null;
    }

    /** Sınır anahtarı için aktör: oturum açmış kullanıcı kimliği, yoksa IP. */
    private function actorKey(Request $request): string
    {
        $user = $request->user();

        return $user ? 'u:' . $user->getAuthIdentifier() : 'ip:' . $request->ip();
    }
}
