<?php

namespace App\Http\Controllers;

use App\Services\TodoImages;
use Illuminate\Http\Request;

/**
 * GET /storage/{path}?t=…&e=…&s=… — iş görselinin RUNNER yolu (todo-images/…). Yalnız geçerli imzayla verir.
 *
 * 16.11.2026: bu rota eskiden public diskteki her dosyayı oturumsuz ve imzasız veriyordu (Cache-Control: public);
 * portal kapansa ya da silinse de bağlantıyı bilen görseli açıyordu. Artık imzasız istek 404'tür. İmzayı ajan API'si
 * üretir (App\Services\TodoImages::signedPaths); panel ve portal görseli kendi yetkili uçlarından alır.
 *
 * YÖNLENDİRMEZ, baytları kendisi akıtır: runner görselleri `curl -s` ile çeker ve yönlendirmeyi izlemez
 * (scripts/config-manager.py). Dosyalar 11.10.2026'dan beri S3'te (claw-storage, özel nesneler). Oturum açmaz.
 */
class StorageFileController
{
    public function __invoke(Request $request, string $path)
    {
        $todo = TodoImages::todoForSigned($path, $request->query('t'), $request->query('e'), $request->query('s'));
        abort_if($todo === null, 404);

        return TodoImages::stream($path);
    }

    /** Yalnız düz göreli yol: boş, ".", ".." ve gizli (nokta ile başlayan) parça yok. */
    public static function gecerliYol(string $path): bool
    {
        foreach (explode('/', $path) as $parca) {
            if ($parca === '' || str_starts_with($parca, '.') || str_contains($parca, '\\')) {
                return false;
            }
        }

        return true;
    }
}
