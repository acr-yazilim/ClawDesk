<?php

namespace App\Services\Decisions;

use App\Models\Todo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Karar sorusunun görselleri — TEK YER (04.11.2026, docs/IS-SURESI.md bölüm 5 "Hedef ve görsel").
 *
 * Örnek: dizi motorunun sahne ya da karakter seti onayı. Ajan soruyu açarken sıralı görsel listesi gönderir; panel,
 * portal ve Telegram aynı listeyi gösterir.
 *
 *   • Yalnız PNG, JPEG, WebP. Gerçek tür içerikten okunur (uzantıya bakılmaz); SVG ve öteki türler reddedilir.
 *   • Kod çözmeden ÖNCE boyut denetlenir (en uzun kenar, toplam piksel, istek toplamı): sıkıştırma bombası belleği
 *     tüketemez. Görseller SIRAYLA işlenip yazılır; bellekte aynı anda tek görsel durur.
 *   • Görsel GD ile yeniden kodlanır: gömülü veri (EXIF, konum) ve çok biçimli dosya içeriği atılır.
 *   • Özel diske (`local`; canlıda S3 `private/`) sunucunun ürettiği adla yazılır; herkese açık adresi yoktur.
 *     Görüntüleme yalnız yetkili uçtan (panel: proje sahibi, portal: o portal) ve yalnız sorunun güncel listesinden.
 *   • Diske yazma veritabanı işleminin DIŞINDA yapılır (global kural: işlem içinde dosya aktarımı yok). Soru açılamazsa
 *     yazılan dosyalar silinir.
 */
class DecisionImages
{
    public const DISK = 'local';

    public const MAX_COUNT = 10;

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_SIDE = 4096;

    // Dikey 4K (2160 × 3840). GD bir pikseli ~4–5 baytta tutar: tek görsel ~40 MB; görseller SIRAYLA işlenir (128 MB bellek)
    public const MAX_PIXELS = 8_294_400;

    /** İstekteki görsellerin toplamı ve yeniden kodlanmış tek görselin üst sınırı (bellek ve Telegram 10 MB sınırı). */
    public const MAX_TOTAL_BYTES = 25 * 1024 * 1024;

    public const MAX_OUTPUT_BYTES = 9 * 1024 * 1024;

    private const TYPES = [
        IMAGETYPE_PNG => ['png', 'image/png'],
        IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
        IMAGETYPE_WEBP => ['webp', 'image/webp'],
    ];

    /**
     * Yüklenen dosyaları SIRAYLA doğrular, yeniden kodlar ve özel diske yazar (bellekte aynı anda tek görsel; Astra,
     * 04.11.2026). Herhangi biri geçmezse o ana kadar yazılanlar silinir ve hiçbir şey kalmaz. Dönüş: sorunun görsel
     * listesi (veritabanına yazılır). Veritabanı işleminin DIŞINDA çağrılır.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, mime: string, w: int, h: int, bytes: int, sha256: string}>
     *
     * @throws ValidationException
     */
    public function storeUploads(Todo $todo, array $files): array
    {
        $files = array_values($files);
        if (count($files) > self::MAX_COUNT) {
            throw ValidationException::withMessages(['images' => 'En çok '.self::MAX_COUNT.' görsel gönderilir.']);
        }
        $total = array_sum(array_map(fn ($f) => $f instanceof UploadedFile ? (int) $f->getSize() : 0, $files));
        if ($total > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages(['images' => 'Görsellerin toplamı en çok '.(self::MAX_TOTAL_BYTES / 1024 / 1024).' MB olur.']);
        }
        $meta = [];
        try {
            foreach ($files as $i => $file) {
                $img = $this->prepareOne($file, "images.$i");
                $path = 'decision-images/'.$todo->id.'/'.Str::lower(Str::random(32)).'.'.$img['ext'];
                $kayit = ['path' => $path, 'mime' => $img['mime'], 'w' => $img['w'], 'h' => $img['h'],
                    'bytes' => strlen($img['bytes']), 'sha256' => hash('sha256', $img['bytes'])];
                $meta[] = $kayit; // yazma yarıda kalsa da temizlik listesinde olsun
                if (! Storage::disk(self::DISK)->put($path, $img['bytes'])) {
                    throw new \RuntimeException('Karar görseli kaydedilemedi.');
                }
                unset($img);
            }
        } catch (\Throwable $e) {
            $this->delete($meta);
            throw $e;
        }

        return $meta;
    }

    /** @param  list<array{path: string}>|null  $meta */
    public function delete(?array $meta): void
    {
        foreach ((array) $meta as $m) {
            if (is_array($m) && isset($m['path']) && is_string($m['path']) && str_starts_with($m['path'], 'decision-images/')) {
                // Silinemeyen dosya günlüğe yazılır (sessiz yutulmaz; yerel disk false döner); iş akışını durdurmaz
                if (rescue(fn () => Storage::disk(self::DISK)->delete($m['path']), false) === false) {
                    Log::warning('Karar görseli silinemedi', ['yol' => $m['path']]);
                }
            }
        }
    }

    /**
     * İşin bütün karar görselleri (güncel liste ve önceki yarım kalmış yazmalar dahil): iş ya da proje silinince
     * `decision-images/<iş>/` klasörü boşaltılır. Hata günlüğe yazılır, silmeyi durdurmaz.
     */
    public function deleteAllFor(int $todoId): void
    {
        $klasor = 'decision-images/'.$todoId;
        try {
            // Yerel disk hata vermez, false döner: sonuç denetlenir (sessiz kalmasın)
            if (Storage::disk(self::DISK)->deleteDirectory($klasor) === false) {
                Log::warning('Karar görselleri silinemedi', ['klasor' => $klasor]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Görsel listesinin özeti (karar imzası ve sürüm denetimi için): sıralı sha256 listesi. Görselsizse boş dize. */
    public static function digest(?array $meta): string
    {
        $shas = array_values(array_map(fn ($m) => (string) ($m['sha256'] ?? ''), array_filter((array) $meta, 'is_array')));

        return $shas === [] ? '' : hash('sha256', implode("\n", $shas));
    }

    /** Sorunun güncel listesindeki n'inci görselin içeriği; yoksa null. */
    public function contents(Todo $todo, int $n): ?array
    {
        $m = array_values((array) ($todo->decision_images ?? []))[$n] ?? null;
        if (! is_array($m) || ! isset($m['path'], $m['mime']) || ! str_starts_with((string) $m['path'], 'decision-images/'.$todo->id.'/')) {
            return null;
        }
        $bytes = rescue(fn () => Storage::disk(self::DISK)->get($m['path']), null, report: false);

        return is_string($bytes) ? ['bytes' => $bytes, 'mime' => (string) $m['mime'], 'name' => basename((string) $m['path'])] : null;
    }

    /**
     * Yetki denetimi çağıranda yapılmıştır. Görseli yanıt olarak verir. `$version` sorunun sürümü olmalıdır: yeni soru
     * açılınca eski adres 404 olur ve önbellek tutulmaz (eski görselle yeni karar onaylanmasın; Astra, 04.11.2026).
     */
    public function response(Todo $todo, int $version, int $n): Response
    {
        abort_if($version !== (int) $todo->decision_version, 404);
        $c = $this->contents($todo, $n);
        abort_if($c === null, 404);

        return response($c['bytes'], 200, [
            'Content-Type' => $c['mime'],
            'Content-Disposition' => 'inline; filename="'.$c['name'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    /** Ekranlara giden özet: sıra, en, boy (yol gizli). */
    public static function summary(?array $meta): array
    {
        return array_values(array_map(fn ($m, $i) => ['index' => $i, 'w' => (int) ($m['w'] ?? 0), 'h' => (int) ($m['h'] ?? 0)],
            $list = array_values(array_filter((array) $meta, 'is_array')), array_keys($list)));
    }

    private function prepareOne(mixed $file, string $field): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages([$field => $m]);
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            $fail('Görsel yüklenemedi.');
        }
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_BYTES) {
            $fail('Görsel en çok '.(self::MAX_BYTES / 1024 / 1024).' MB olur.');
        }
        $info = @getimagesize($file->getRealPath());
        if (! is_array($info) || ! isset(self::TYPES[$info[2] ?? 0])) {
            $fail('Yalnız PNG, JPEG ya da WebP görsel gönderilir.');
        }
        [$w, $h, $type] = [(int) $info[0], (int) $info[1], (int) $info[2]];
        if ($w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > self::MAX_PIXELS) {
            $fail('Görsel en çok '.self::MAX_SIDE.' piksel kenarlı ve dikey 4K (2160×3840) kadar pikselli olur.');
        }
        $raw = file_get_contents($file->getRealPath());
        $im = $raw === false ? false : @imagecreatefromstring($raw);
        unset($raw);
        if (! $im instanceof \GdImage) {
            $fail('Görsel çözülemedi.');
        }
        try {
            [$ext, $mime] = self::TYPES[$type];
            imagealphablending($im, false);
            imagesavealpha($im, true);
            ob_start();
            $ok = match ($type) {
                IMAGETYPE_PNG => imagepng($im, null, 6),
                IMAGETYPE_JPEG => imagejpeg($im, null, 90),
                IMAGETYPE_WEBP => imagewebp($im, null, 90),
            };
            $bytes = (string) ob_get_clean();
        } finally {
            imagedestroy($im);
        }
        if (! $ok || $bytes === '') {
            $fail('Görsel yeniden kodlanamadı.');
        }
        if (strlen($bytes) > self::MAX_OUTPUT_BYTES) {
            $fail('Görsel yeniden kodlanınca çok büyüyor; daha küçük ya da JPEG/WebP gönderin.');
        }

        return ['bytes' => $bytes, 'ext' => $ext, 'mime' => $mime, 'w' => $w, 'h' => $h];
    }
}
