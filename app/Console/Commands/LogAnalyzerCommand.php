<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class LogAnalyzerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'logs:analyze {--dir= : Log dizini (varsayılan: storage/logs — testler için)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Yeni log içeriğini offset takibiyle (truncate ETMEDEN) Gemini ile analiz eder ve todo açar; aynı hata türü 24 saatte bir iş açar.';

    /**
     * Tek koşuda dosya başına tüketilecek azami yeni bayt. Gemini prompt sınırıyla
     * (4000 bayt) hizalıdır: offset yalnız GÖNDERİLEN içerik kadar ilerler, kalan
     * içerik sonraki koşularda işlenir — tüketilip analiz edilmeyen aralık kalmaz.
     */
    private const MAX_CHUNK_BYTES = 4096;

    /** Okunan ama henüz commit edilmemiş offset'ler (analiz başarısızsa ilerletilmez). */
    private array $pendingOffsets = [];

    /** Aynı hata türü (imza) bu süre içinde ikinci iş açmaz ve Gemini'ye yeniden gitmez; yalnız sayılır. */
    public const TEKRAR_PENCERESI_SAAT = 24;

    /** Pencere bitince imza kaydı bu kadar daha durur: yeni işe "önceki pencerede N kez görüldü" notu düşmek için. */
    private const IMZA_SAKLAMA_SAAT = 48;

    /** Bir işe yazılan en çok kayıt satırı ve satır uzunluğu. */
    private const ISTE_EN_COK_KAYIT = 10;
    private const KAYIT_SATIRI_UZUNLUGU = 300;

    /**
     * Uyarı ve üstü seviyeli kayıt başı: Laravel "[zaman] production.ERROR: mesaj {bağlam}" ya da düz "ERROR: mesaj".
     * Yığın izi satırları (#0 …) ve içinde "ERROR" sözcüğü geçen INFO kaydı kayıt başı sayılmaz.
     */
    private const KAYIT_BASI = '/^(?:\[([^\]\n]*)\][ \t]*)?(?:[\w-]+\.)?(WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):[ \t]?(.*)$/m';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Anahtar kontrolü TÜKETİMDEN ÖNCE — eski sürüm logu önce siliyordu,
        // anahtar yoksa içerik analiz edilmeden yok oluyordu.
        $apiKey = config('services.gemini.key');
        if (!$apiKey) {
            $this->error('GEMINI_API_KEY tanımlı değil — log tüketilmedi (veri kaybı yok).');
            return 1;
        }

        // Düğüm başına kilit (paylaşımlı Redis): 11.10.2026'dan beri storage/logs her düğümde YEREL (JuiceFS kalktı);
        // komut iki düğümde de koşar ve her düğüm yalnız kendi günlüğünü okur. Kilit aynı düğümde üst üste binen
        // koşuları engeller, öbür düğümü bekletmez.
        $lock = Cache::lock('logs:analyze:running:' . gethostname(), 600);
        if (!$lock->get()) {
            $this->info('Önceki koşu hâlâ sürüyor, bu tur atlandı.');
            return 0;
        }

        try {
            return $this->analyzeAll($apiKey);
        } finally {
            $lock->release();
        }
    }

    private function analyzeAll(string $apiKey): int
    {
        $analyzed = 0;
        foreach ($this->candidateLogFiles() as $logPath) {
            $chunk = $this->readNewContent($logPath);
            if ($chunk === null || trim($chunk) === '') {
                continue;
            }

            // Sırlar ve kişisel veri en başta maskelenir: Gemini'ye giden metin de işe yazılan kayıt satırları da bundan çıkar.
            $temiz = $this->redactPersonalData($this->redactSecrets($chunk));
            $kayitlar = self::kayitlar($temiz);

            // Uyarı ya da hata kaydı olmayan parça (yalnız INFO/DEBUG ya da başı önceki parçada kalmış yığın izi) Gemini'ye
            // gitmez ve todo açmaz; okunan yer ilerler (25.10.2026: eskiden her 4 KB'lık parça Pro'ya gidiyordu).
            if ($kayitlar === []) {
                $this->commitOffset($logPath);
                $this->info(basename($logPath) . ': ' . strlen($chunk) . ' bayt okundu, uyarı/hata kaydı yok — Gemini çağrılmadı.');
                continue;
            }

            // Tekrar süzgeci (27.10.2026): bir kesinti dakikalarca aynı hatayı yazar ve eskiden her parça ayrı iş açıyordu
            // (6 ve 22 Ekim'de 66 kopya iş). Yalnız pencere içinde ilk kez görülen hata türü Gemini'ye gider ve iş açar.
            $ayrim = $this->imzalariAyir($kayitlar);
            if ($ayrim === null) {
                $this->error(basename($logPath) . ': imza kilidi alınamadı, offset ilerletilmedi.');
                continue;
            }
            [$yeni, $bilinen] = $ayrim;
            if ($yeni === []) {
                $this->commitOffset($logPath);
                $this->info(basename($logPath) . ': ' . count($bilinen) . ' hata türü son ' . self::TEKRAR_PENCERESI_SAAT
                    . ' saatte zaten bildirildi — yeni iş açılmadı.');
                continue;
            }

            $this->info(basename($logPath) . ': ' . strlen($chunk) . ' bayt yeni log analiz ediliyor.');
            $analysis = $this->analyzeWithGemini($temiz, $apiKey);

            if ($analysis === null) {
                // Offset İLERLETİLMEDİ → aynı içerik sonraki koşuda yeniden denenir; log dosyasına dokunulmaz.
                // Yeni imzalar da geri bırakılır, yoksa sonraki koşu onları "bilinen" sayıp hiç bildirmezdi.
                $this->imzalariBirak($yeni);
                $this->error(basename($logPath) . ': analiz başarısız, offset ilerletilmedi.');
                continue;
            }

            $this->commitOffset($logPath);
            $todoId = $this->createTodoTicket($analysis, $kayitlar, $yeni, count($bilinen));
            if ($todoId !== null) {
                $this->imzalaraIsYaz(array_keys($yeni), $todoId);
            }
            $analyzed++;
        }

        if ($analyzed === 0) {
            $this->info('Analiz edilecek yeni log içeriği yok.');
        }

        return 0;
    }

    /**
     * Analiz adayı log dosyaları: BU düğümün hostname'li (ya da hostname'siz) daily dosyalarından bugünkü + dünkü
     * (gece yarısı sınırı) ve single-kanal kalıntısı laravel.log. Başka düğümün hostname'li dosyası (geçişte
     * kopyalanmış olabilir) alınmaz: onu kendi düğümü analiz eder (11.10.2026: storage/logs her düğümde yerel).
     */
    private function candidateLogFiles(): array
    {
        $dir = rtrim($this->option('dir') ?: storage_path('logs'), '/');
        $today = now()->format('Y-m-d');
        $yesterday = now()->subDay()->format('Y-m-d');

        $host = gethostname();
        $files = array_filter(glob($dir . '/laravel*.log') ?: [], function ($f) use ($today, $yesterday, $host) {
            $name = basename($f);
            if ($name === 'laravel.log') {
                return true;
            }
            // laravel-<host>-<gün>.log ya da hostname'siz laravel-<gün>.log
            if (!preg_match('/^laravel-(?:(.+)-)?(\d{4}-\d{2}-\d{2})\.log$/', $name, $m)) {
                return false;
            }
            if ($m[1] !== '' && $m[1] !== $host) {
                return false; // başka düğümün dosyası
            }
            return in_array($m[2], [$today, $yesterday], true);
        });

        return array_values(array_filter($files, fn ($f) => is_file($f) && filesize($f) > 0));
    }

    /**
     * Hostname'li dosyanın adı zaten düğüme özgü (laravel-<host>-<gün>.log) → anahtar eskisi gibi dosya adı
     * (geçişte sayaç kaybolmasın, aynı içerik yeniden analiz edilip mükerrer todo açılmasın). Düğüme özgü olmayan
     * ad (laravel.log, laravel-<gün>.log) her düğümde AYRI dosyadır → anahtara hostname girer, iki düğüm birbirinin
     * sayacını ezmez.
     */
    private function offsetKey(string $logPath): string
    {
        $name = basename($logPath);
        $host = gethostname();

        return str_starts_with($name, "laravel-{$host}-")
            ? 'logs:analyze:offset:' . $name
            : 'logs:analyze:offset:' . $host . ':' . $name;
    }

    /**
     * Dosyanın daha önce analiz edilmemiş kısmını okur; dosyayı DEĞİŞTİRMEZ.
     */
    private function readNewContent(string $logPath): ?string
    {
        clearstatcache(true, $logPath);
        $size = filesize($logPath);
        $offset = (int) Cache::get($this->offsetKey($logPath), 0);

        if ($offset > $size) {
            $offset = 0; // dosya küçülmüş (elle truncate/rotasyon) → baştan oku
        }
        if ($offset >= $size) {
            return null;
        }

        $fh = fopen($logPath, 'r');
        if ($fh === false) {
            return null;
        }
        fseek($fh, $offset);
        $chunk = stream_get_contents($fh, self::MAX_CHUNK_BYTES);
        fclose($fh);

        if ($chunk === false || $chunk === '') {
            return null;
        }

        // Dosyada devamı varsa satır sınırına hizala: yarım log satırı / ortadan
        // bölünmüş UTF-8 karakteri göndermeyiz, kalan sonraki koşuda işlenir.
        if ($offset + strlen($chunk) < $size) {
            $nl = strrpos($chunk, "\n");
            if ($nl !== false) {
                $chunk = substr($chunk, 0, $nl + 1);
            } else {
                // Tek dev satır (newline yok): sondaki bölünmüş UTF-8 baytlarını kırp
                $trimmed = $chunk;
                while ($trimmed !== '' && (ord(substr($trimmed, -1)) & 0b11000000) === 0b10000000) {
                    $trimmed = substr($trimmed, 0, -1);
                }
                if ($trimmed !== '') {
                    $chunk = $trimmed;
                }
            }
        }

        $this->pendingOffsets[$logPath] = $offset + strlen($chunk);

        return $chunk;
    }

    /**
     * Parçadaki uyarı ve üstü kayıtlar, imzaya göre tekilleştirilmiş (her imzanın ilk kaydı, parçadaki sırayla).
     * Her kayıt: zaman, seviye, mesaj (bağlam JSON'u atılmış), istisna sınıfı ve yeri (varsa), imza.
     *
     * @return array<string, array{zaman: string, seviye: string, mesaj: string, istisna: ?string, yer: ?string, imza: string}>
     */
    public static function kayitlar(string $chunk): array
    {
        preg_match_all(self::KAYIT_BASI, $chunk, $eslesmeler, PREG_SET_ORDER);

        $kayitlar = [];
        foreach ($eslesmeler as $m) {
            $govde = $m[3];
            // Laravel bağlamı mesajdan sonra " {…}" ve " […]" olarak gelir; istisna sınıfı ve yeri bağlamdadır.
            $kesim = strpos($govde, ' {"');
            $mesaj = $kesim === false ? $govde : substr($govde, 0, $kesim);
            $mesaj = trim(preg_replace('/(?:\s+(?:\[\]|\{\}))+\s*$/', '', $mesaj) ?? $mesaj);
            $baglam = $kesim === false ? '' : substr($govde, $kesim);

            $istisna = $yer = null;
            if (preg_match('/\[object\] \(([A-Za-z_\\\\][\w\\\\]*)\(code: [^)]*\): .*? at (\S+?:\d+)\)/', $baglam, $im)) {
                $istisna = stripslashes($im[1]);
                $yer = preg_replace('#^'.preg_quote(base_path().'/', '#').'#', '', stripslashes($im[2]));
            }

            $imza = self::imza($m[2], $mesaj, $istisna);
            $kayitlar[$imza] ??= [
                'zaman' => $m[1],
                'seviye' => $m[2],
                'mesaj' => $mesaj,
                'istisna' => $istisna,
                'yer' => $yer,
                'imza' => $imza,
            ];
        }

        return $kayitlar;
    }

    /**
     * Hata türünün imzası: seviye + istisna sınıfı + mesaj; sayılar, kimlikler ve zaman damgaları "#" olur. Böylece
     * "where id = 33" ile "where id = 34" ya da farklı saniyelerde yazılan aynı kilit hatası tek tür sayılır.
     */
    public static function imza(string $seviye, string $mesaj, ?string $istisna = null): string
    {
        $n = preg_replace([
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            '/\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b/i',
            '/\d+/',
            '/#(?:[\s.:\-\/]*#)+/',
            '/\s+/',
        ], ['#', '#', '#', '#', ' '], $mesaj) ?? $mesaj;

        return trim($seviye . ' ' . ($istisna ? $istisna . ' ' : '') . mb_substr(trim($n), 0, 200));
    }

    private static function imzaAnahtari(string $imza): string
    {
        return 'logs:analyze:imza:' . sha1($imza);
    }

    /** İmza kaydının kalan saklama süresi (saniye): pencere sonu + ek saklama. */
    private static function saklamaSuresi(array $kayit): int
    {
        $son = (int) ($kayit['bitis'] ?? 0) + (self::IMZA_SAKLAMA_SAAT - self::TEKRAR_PENCERESI_SAAT) * 3600;

        return max(60, $son - now()->timestamp);
    }

    /**
     * Kayıtları "yeni" (pencere içinde ilk kez görülen) ve "bilinen" olarak ayırır; yeni imzayı hemen sahiplenir. İki
     * düğüm aynı kesintiyi aynı dakikada görür, bu yüzden okuma ve yazma tek kilit altındadır: ikinci düğüm aynı hatayı
     * "bilinen" görür ve ikinci iş açmaz. Kilit alınamazsa null (offset ilerlemez, sonraki koşu yeniden dener).
     *
     * @return array{0: array<string, ?array>, 1: list<string>}|null  [yeni imza => önceki pencerenin kaydı ya da null, bilinen imzalar]
     */
    private function imzalariAyir(array $kayitlar): ?array
    {
        try {
            return Cache::lock('logs:analyze:imza-kilidi', 30)->block(10, function () use ($kayitlar) {
                $simdi = now()->timestamp;
                $yeni = $bilinen = [];
                foreach (array_keys($kayitlar) as $imza) {
                    $anahtar = self::imzaAnahtari($imza);
                    $kayit = Cache::get($anahtar);

                    if (is_array($kayit) && ($kayit['bitis'] ?? 0) > $simdi) {
                        $kayit['tekrar'] = (int) ($kayit['tekrar'] ?? 0) + 1;
                        Cache::put($anahtar, $kayit, self::saklamaSuresi($kayit));
                        $bilinen[] = $imza;
                        continue;
                    }

                    Cache::put($anahtar, [
                        'bitis' => $simdi + self::TEKRAR_PENCERESI_SAAT * 3600,
                        'tekrar' => 0,
                        'is' => null,
                    ], self::IMZA_SAKLAMA_SAAT * 3600);
                    $yeni[$imza] = is_array($kayit) ? $kayit : null;
                }

                return [$yeni, $bilinen];
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return null;
        }
    }

    /** Analiz başarısızsa sahiplenilen imzaları eski hâline döndürür; içerik sonraki koşuda yeni sayılır. */
    private function imzalariBirak(array $yeni): void
    {
        foreach ($yeni as $imza => $onceki) {
            $anahtar = self::imzaAnahtari($imza);
            if ($onceki === null) {
                Cache::forget($anahtar);
            } else {
                Cache::put($anahtar, $onceki, self::saklamaSuresi($onceki));
            }
        }
    }

    /** Açılan işin kimliğini imza kaydına yazar: pencere bitince açılan yeni iş öncekini gösterir. */
    private function imzalaraIsYaz(array $imzalar, int $todoId): void
    {
        foreach ($imzalar as $imza) {
            $anahtar = self::imzaAnahtari($imza);
            $kayit = Cache::get($anahtar);
            if (is_array($kayit)) {
                $kayit['is'] = $todoId;
                Cache::put($anahtar, $kayit, self::saklamaSuresi($kayit));
            }
        }
    }

    private function commitOffset(string $logPath): void
    {
        if (isset($this->pendingOffsets[$logPath])) {
            Cache::put($this->offsetKey($logPath), $this->pendingOffsets[$logPath], now()->addDays(30));
        }
    }

    /**
     * Log içeriğinden sır/credential görünen değerleri maskeler.
     * Üçüncü tarafa (Gemini) ham token/şifre/DSN gönderilmesini engeller.
     */
    private function redactSecrets(string $text): string
    {
        $patterns = [
            // key=value biçiminde hassas anahtarlar
            '/\b(password|passwd|pwd|secret|token|api[_-]?key|apikey|authorization|bearer|access[_-]?key|private[_-]?key|app[_-]?key|db[_-]?password|redis[_-]?password|merchant[_-]?key|merchant[_-]?salt)\b\s*[:=]\s*\S+/i',
            // base64: app key
            '/base64:[A-Za-z0-9+\/=]{20,}/',
            // Bearer / token başlıkları
            '/Bearer\s+[A-Za-z0-9._\-]+/i',
            // Telegram bot token
            '/\b\d{6,}:[A-Za-z0-9_-]{20,}\b/',
            // mysql/redis/pgsql DSN
            '/\b(mysql|pgsql|redis|rediss):\/\/[^\s"\']+/i',
            // JWT (header.payload.signature)
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{5,}(\.[A-Za-z0-9_-]+)?/',
            // AWS access key id
            '/\bAKIA[0-9A-Z]{16}\b/',
        ];
        $redacted = preg_replace($patterns, '[REDACTED]', $text);
        return $redacted ?? $text;
    }

    /**
     * Kişisel veriyi maskeler (23.09.2026 — genel kullanım / KVKK).
     *
     * Platform günlüğü BÜTÜN kullanıcıların hatalarını içerir ve üçüncü tarafa
     * (Gemini) gider. Hata analizine gereken şey dosya:satır ve hata türüdür;
     * kullanıcıya ait değerler gerekmez. Maskelenenler:
     *  - SQL hata satırlarındaki metin değerleri (iş başlığı, açıklama, ad …)
     *  - e-posta, telefon, IPv4/IPv6
     *  - platform anahtarları (dpk_/cpk_/ppk_) ve Telegram bağlama kodları
     * Tarih/saat damgaları ve dosya:satır bilgisi KORUNUR.
     */
    private function redactPersonalData(string $text): string
    {
        // SQL satırlarında tırnak içindeki bütün değerler → '?'
        $text = preg_replace_callback('/^.*\bSQL:.*$/m', function ($m) {
            return preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $m[0]) ?? $m[0];
        }, $text) ?? $text;

        $patterns = [
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[E-POSTA]',
            '/\b(?:dpk|cpk|ppk)_[0-9a-f]{16,}\b/i' => '[ANAHTAR]',
            '/\b(?:lnk|plk)[a-z0-9]{21}\b/' => '[KOD]',
            // TR cep: +90 5xx xxx xx xx / 05xx… ; uluslararası: + ile başlayan
            '/(?<![\d.])(?:\+?90[\s\-]?)?0?5\d{2}[\s\-]?\d{3}[\s\-]?\d{2}[\s\-]?\d{2}(?!\d)/' => '[TELEFON]',
            '/\+\d{1,3}[\s\-]?\d[\d\s\-]{7,13}\d/' => '[TELEFON]',
            '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => '[IP]',
            // IPv6 (tam biçim 5+ grup ya da '::' kısaltmalı — saat damgası 12:30:45 eşleşmez)
            '/\b(?:[0-9a-f]{1,4}:){4,7}[0-9a-f]{1,4}\b/i' => '[IP]',
            '/\b(?:[0-9a-f]{1,4}:){1,6}:(?:[0-9a-f]{1,4}:?){1,6}\b/i' => '[IP]',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }

    private function analyzeWithGemini(string $errorLog, string $apiKey): ?string
    {
        // mb_strcut: bayt sınırlı ama UTF-8 karakterlerini ortadan bölmez
        $prompt = "Aşağıdaki Laravel hata (error) logunu analiz et. Sorunun ne olduğunu, hangi dosyada ve satır numarasına işaret ettiğini açıkça belirt. Nasıl çözülebileceği hakkında öneriler sun. Yorumunda mutlaka dosya ismi (file_name) ve satır (line) belirt; sonrasında hatanın nasıl çözülebileceği hakkında çözüm odaklı bilgi ver. Log Özeti:\n\n" . mb_strcut($errorLog, 0, 4000, 'UTF-8');

        try {
            // API anahtarı URL query yerine header ile gönderilir (proxy/log sızıntısını önler)
            $model = config('services.gemini.izleme_modeli');
            $response = Http::withHeaders(['x-goog-api-key' => $apiKey])
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt]
                        ]
                    ]
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
            }

            $this->error("Gemini API error: " . $response->body());
            return null;
        } catch (\Exception $e) {
            $this->error("HTTP request failed: " . $e->getMessage());
            return null;
        }
    }

    /**
     * İşi açar ve kimliğini döndürür (açılamazsa null). Başlık ilk yeni hatayı taşır: panelde 66 aynı başlık yerine her iş
     * kendi hatasıyla görünür. Açıklamanın başında günlükteki gerçek kayıt satırları (maskeli) durur; Gemini yorumu sonra gelir.
     *
     * @param array<string, array> $kayitlar  kayitlar() çıktısı
     * @param array<string, ?array> $yeni     imzalariAyir() çıktısının yeni imzaları (önceki pencerenin kaydıyla)
     */
    private function createTodoTicket(string $analysis, array $kayitlar, array $yeni, int $bilinenSayisi): ?int
    {
        $apiUrl = config('services.acr_claw.url');
        $apiKey = config('services.acr_claw.key');

        if (!$apiUrl || !$apiKey) {
            $this->error("ACR_CLAW_URL veya ACR_CLAW_KEY eksik (.env) — todo açılamadı. Log dosyası korunuyor.");
            return null;
        }

        $ilk = $kayitlar[array_key_first($yeni)];
        $title = 'Sistem Hatası (Log Otomasyonu): ' . mb_strimwidth($ilk['seviye'] . ' ' . $ilk['mesaj'], 0, 150, '…');

        $satirlar = [];
        foreach (array_slice(array_keys($yeni), 0, self::ISTE_EN_COK_KAYIT) as $imza) {
            $k = $kayitlar[$imza];
            $satir = '- ' . ($k['zaman'] !== '' ? "[{$k['zaman']}] " : '') . $k['seviye'] . ' ' . $k['mesaj'];
            if ($k['istisna'] !== null) {
                $satir .= " — {$k['istisna']}, {$k['yer']}";
            }
            $satirlar[] = mb_strimwidth($satir, 0, self::KAYIT_SATIRI_UZUNLUGU, '…');

            $onceki = $yeni[$imza];
            if ($onceki !== null && (int) ($onceki['tekrar'] ?? 0) > 0) {
                $satirlar[] = '  (önceki ' . self::TEKRAR_PENCERESI_SAAT . ' saatte ' . (int) $onceki['tekrar'] . ' kez daha görüldü'
                    . (!empty($onceki['is']) ? ", iş #{$onceki['is']}" : '') . ')';
            }
        }
        if (count($yeni) > self::ISTE_EN_COK_KAYIT) {
            $satirlar[] = '- … ve ' . (count($yeni) - self::ISTE_EN_COK_KAYIT) . ' hata türü daha';
        }
        if ($bilinenSayisi > 0) {
            $satirlar[] = "- Bu parçada ayrıca daha önce bildirilmiş {$bilinenSayisi} hata türü var (yeni iş açılmadı).";
        }

        $description = 'Günlük kayıtları (düğüm: ' . gethostname() . '; sırlar ve kişisel veri maskeli):' . "\n"
            . implode("\n", $satirlar) . "\n\n"
            . 'Aynı hata türü ' . self::TEKRAR_PENCERESI_SAAT . ' saat içinde yeniden görülürse yeni iş açılmaz; yalnız sayılır.' . "\n\n"
            . 'Gemini Log Analizi Çıktısı (' . config('services.gemini.izleme_modeli') . "):\n\n" . $analysis;

        try {
            $response = Http::withHeaders([
                'X-API-Key' => $apiKey
            ])->post("{$apiUrl}/todos", [
                        'title' => $title,
                        'description' => $description,
                        'priority' => 'high',
                        'status' => 'open' // Just make it open so it enters the flow or review
                    ]);

            if ($response->successful()) {
                $this->info("Todo ticket created successfully.");
                $id = $response->json('todo.id');

                return is_numeric($id) ? (int) $id : null;
            }

            $this->error("Failed to create todo ticket: " . $response->body());
        } catch (\Exception $e) {
            $this->error("Failed to POST to Todo API: " . $e->getMessage());
        }

        return null;
    }
}
