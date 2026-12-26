<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Todo;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * İş görsellerine (todos.images) erişim — TEK YER (16.11.2026).
 *
 * Görseller public diskte "todo-images/<ad>" yoluyla durur; veritabanında göreli yol saklanır. Disk ve nesneler herkese
 * açık değildir; görseli yalnız bu sınıf verir ve her yolun kendi yetkisi vardır:
 *
 *   • Panel  → GET /api/admin/todos/{id}/images/{n}                         (panel oturumu; AdminApiController::todoImage)
 *   • Portal → GET /api/portal/{istemci}/p/{anahtar}/todos/{id}/images/{n}  (portal anahtarı; ::portalTodoImage)
 *   • Runner → GET /storage/<yol>?t=<iş>&e=<bitiş>&s=<imza>                 (kısa ömürlü imza; StorageFileController)
 *
 * Runner neden imzalı adres kullanır: kurulu runner'ların istemi adresi "/storage/" + yol diye kurar ve görseli başlıksız
 * `curl -s` ile çeker (scripts/config-manager.py). Ajan API'si yolu imzasıyla verir ("todo-images/a.png?t=…"); runner
 * değişmeden çalışır. İmza işe, yola ve bitiş anına bağlıdır; iş silinirse ya da görsel işten çıkarsa geçersiz olur.
 * İmzasız /storage/… isteği 404'tür.
 *
 * Yetki denetimi (oturum, portal anahtarı) çağıranda yapılır; bu sınıf yalnız "bu iş, bu görsel" bağını denetler.
 */
final class TodoImages
{
    public const DISK = 'public';

    /** Yalnız bu klasördeki dosya iş görseli sayılır; başka yol imzalanmaz ve verilmez. */
    public const ONEK = 'todo-images/';

    /** Runner'a verilen imzanın ömrü (dakika). Ajan işi her okuduğunda yeni imza alır. */
    public const IMZA_DAKIKA = 60;

    /** Düz göreli yol mu ve iş görseli klasöründe mi? ("..", gizli parça, ters eğik çizgi yok) */
    public static function gecerliYol(mixed $yol): bool
    {
        if (! is_string($yol) || ! str_starts_with($yol, self::ONEK) || strlen($yol) > 255) {
            return false;
        }
        foreach (explode('/', $yol) as $parca) {
            if ($parca === '' || str_starts_with($parca, '.') || str_contains($parca, '\\') || str_contains($parca, '?')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Runner'a giden görsel listesi: geçerli her yol imzasıyla ("<yol>?t=…&e=…&s=…"). Tanınmayan değer olduğu gibi kalır
     * (ajanın kendi yazdığı serbest değer olabilir; imzasız olduğu için açılmaz). Görseli olmayan işte null.
     */
    public static function signedPaths(Todo $todo): ?array
    {
        $liste = $todo->images;
        if (! is_array($liste)) {
            return null;
        }
        $bitis = now()->addMinutes(self::IMZA_DAKIKA)->getTimestamp();

        return array_map(fn ($yol) => self::gecerliYol($yol)
            ? $yol.'?'.http_build_query(['t' => $todo->id, 'e' => $bitis, 's' => self::imza((int) $todo->id, $yol, $bitis)])
            : $yol, array_values($liste));
    }

    /**
     * Ajanın yeni işe yazdığı görsel listesi (ajan API'si, POST /todos). Ajan dosya yükleyemez; yalnız kendi projesindeki
     * bir işin görselini yeni işe taşıyabilir (ör. test ajanının açtığı hata kaydı). İmzalı yolun imzası atılır; geçersiz
     * yol ve projenin hiçbir işinde olmayan yol listeye girmez (başka projenin görseli bu yoldan okunamaz).
     */
    public static function ownedPaths(Project $project, mixed $liste): ?array
    {
        $sonuc = [];
        foreach (is_array($liste) ? array_slice($liste, 0, 20) : [] as $deger) {
            $yol = is_string($deger) ? explode('?', $deger, 2)[0] : null;
            if (self::gecerliYol($yol) && ! in_array($yol, $sonuc, true) && $project->todos()->whereJsonContains('images', $yol)->exists()) {
                $sonuc[] = $yol;
            }
        }

        return $sonuc !== [] ? $sonuc : null;
    }

    /** İmzalı /storage isteğinin işi; imza, süre ya da iş–görsel bağı tutmuyorsa null. */
    public static function todoForSigned(string $yol, mixed $t, mixed $e, mixed $s): ?Todo
    {
        if (! self::gecerliYol($yol) || ! self::sayi($t) || ! self::sayi($e) || ! is_string($s)) {
            return null;
        }
        if (! hash_equals(self::imza((int) $t, $yol, (int) $e), $s) || (int) $e < now()->getTimestamp()) {
            return null;
        }
        $todo = Todo::find((int) $t);

        return $todo !== null && in_array($yol, (array) $todo->images, true) ? $todo : null;
    }

    /** İşin n'inci görseli (panel ve portal). Yetki çağıranda denetlenmiştir. */
    public static function response(Todo $todo, int $n): Response
    {
        $yol = array_values((array) $todo->images)[$n] ?? null;
        abort_unless(self::gecerliYol($yol), 404);

        return self::stream($yol);
    }

    /** Dosyayı akıtır; YÖNLENDİRMEZ (runner curl -s yönlendirme izlemez). */
    public static function stream(string $yol): Response
    {
        abort_unless(self::gecerliYol($yol), 404);
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($yol), 404);

        return $disk->response($yol, null, [
            // Önbellek tutulmaz: portal ya da erişim kapandıktan sonra tarayıcı görseli önbellekten göstermesin (Astra, 16.11.2026)
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private static function imza(int $todoId, string $yol, int $bitis): string
    {
        return hash_hmac('sha256', "todo-gorsel|{$todoId}|{$yol}|{$bitis}", (string) config('app.key'));
    }

    private static function sayi(mixed $v): bool
    {
        return is_string($v) && preg_match('/\A[1-9][0-9]{0,17}\z/', $v) === 1;
    }
}
