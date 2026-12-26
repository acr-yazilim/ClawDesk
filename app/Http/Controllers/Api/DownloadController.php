<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class DownloadController
{
    /**
     * İndirilebilir paketler. Dosyalar downloads diskinde durur (canlıda claw-storage bucket'ı, önek downloads/;
     * yerelde storage/app/downloads) ve scripts/build-downloads.sh ile YALNIZ commit'lenmiş dosyalardan üretilip
     * `indirme:yukle` ile yüklenir; betik sürümü buradaki ilk 'version' değerinden okur (tek kaynak).
     */
    private array $downloads = [
        'mac' => [
            'name' => 'ACR-Claw for macOS',
            'filename' => 'acr-claw-mac.dmg',
            'version' => '1.5.0',
            'size' => '~4 MB',
            'icon' => '🍎',
        ],
        'ubuntu' => [
            'name' => 'ACR-Claw for Ubuntu',
            'filename' => 'acr-claw-linux.tar.gz',
            'version' => '1.5.0',
            'size' => '~30 KB',
            'icon' => '🐧',
        ],
    ];

    /** Yüklenebilir paket adları (indirme:yukle yalnız bunları kabul eder). */
    public static function dosyaAdlari(): array
    {
        return array_column((new self())->downloads, 'filename');
    }

    public function index(): JsonResponse
    {
        return response()->json(['downloads' => $this->downloads]);
    }

    public function download(Request $request, string $platform): JsonResponse
    {
        $user = Auth::guard('web')->user();
        if (!$user) {
            return response()->json(['message' => 'Giriş yapmalısınız.'], 401);
        }

        if (!isset($this->downloads[$platform])) {
            return response()->json(['message' => 'Geçersiz platform.'], 404);
        }

        $info = $this->downloads[$platform];

        if (!Storage::disk('downloads')->exists($info['filename'])) {
            return response()->json([
                'message' => 'İndirme dosyası henüz hazır değil. Lütfen daha sonra tekrar deneyin.',
                'coming_soon' => true,
            ], 404);
        }

        // Signed URL ile indirme (1 saat geçerli)
        $url = url("/api/downloads/{$platform}/file?" . http_build_query([
            'token' => hash_hmac('sha256', "{$user->id}:{$platform}:" . now()->timestamp, config('app.key')),
            'ts' => now()->timestamp,
            'uid' => $user->id,
        ]));

        return response()->json(['url' => $url, 'download' => $info]);
    }

    public function serveFile(Request $request, string $platform)
    {
        // Route auth:web ile korunuyor — kullanıcı kimliği session'dan alınır,
        // query'deki uid'e GÜVENİLMEZ (aksi halde token kendi kendini doğrulayan
        // bir tuple olur ve kimliğe bağlanmaz).
        $user = Auth::guard('web')->user();
        if (!$user) {
            abort(401, 'Giriş yapmalısınız.');
        }

        $token = $request->query('token');
        $ts = $request->query('ts');

        // Token 1 saat geçerli
        if (abs(now()->timestamp - (int) $ts) > 3600) {
            abort(403, 'Link süresi dolmuş.');
        }

        $expected = hash_hmac('sha256', "{$user->id}:{$platform}:{$ts}", config('app.key'));
        if (!hash_equals($expected, $token ?? '')) {
            abort(403, 'Geçersiz token.');
        }

        if (!isset($this->downloads[$platform])) {
            abort(404);
        }

        $info = $this->downloads[$platform];
        $disk = Storage::disk('downloads');

        if (!$disk->exists($info['filename'])) {
            abort(404, 'Dosya bulunamadı.');
        }

        return $disk->download($info['filename'], $info['filename']);
    }
}
