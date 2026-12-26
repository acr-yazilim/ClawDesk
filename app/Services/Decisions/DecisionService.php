<?php

namespace App\Services\Decisions;

use App\Models\Todo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Karar sorusu ve cevabı — TEK YER (docs/IS-SURESI.md "Karar"). Soruyu ajan (dev API) ve kira düzeni (runner kayboldu)
 * açar; cevabı panel, portal ve Telegram düğmesi yazar. Hepsi buradan geçer:
 *
 *   • Her yeni soru `decision_version`'ı artırır: eski sorunun Telegram düğmeleri geçersiz olur.
 *   • Cevap tek seferliktir: satır kilitlenir, ilk cevap geçerlidir. Sonraki cevap "zaten verildi" alır.
 *   • Cevap yazılınca statü `decision` kalır; runner cevabı alıp aynı oturumu sürdürür ve statüyü kendisi değiştirir.
 *   • Soru bir süre tahminiyse (docs/IS-SURESI.md bölüm 6) tahmin AYNI kilitli işlemde sonuçlanır: kabul, ret (iş kapanır)
 *     ya da serbest cevap (yeniden tahmin).
 *   • Sorunun HEDEFİ kimin cevaplayacağıdır (04.11.2026): `portal` ya da `owner`. Boşsa portal işinde portal, öteki işte
 *     sahip. Portal sahibe yönelen soruyu (ör. yayın onayı R7, runner kayboldu) cevaplayamaz; sahip her soruyu cevaplar.
 *   • Soru sıralı görsel listesi taşıyabilir (DecisionImages); yeni soru eski listeyi değiştirir.
 */
class DecisionService
{
    /** Sahip kararının yorum öneki. Portal bu önekle başlayan yorumu {@see OWNER_ANSWER_MASK} olarak gösterir. */
    public const OWNER_ANSWER_PREFIX = '✅ Sahip kararı: ';

    public const OWNER_ANSWER_MASK = '✅ Proje sahibi karar verdi.';

    public const SAVED = 'saved';

    public const NOT_WAITING = 'not_waiting';

    public const ALREADY_ANSWERED = 'already_answered';

    public const STALE = 'stale';

    public const FORBIDDEN = 'forbidden';

    public const TARGET_PORTAL = 'portal';

    public const TARGET_OWNER = 'owner';

    /** Sorunun hedefi: kayıtlıysa o, değilse portal işinde portal, öteki işte sahip. */
    public static function target(Todo $todo): string
    {
        return in_array($todo->decision_target, [self::TARGET_PORTAL, self::TARGET_OWNER], true)
            ? $todo->decision_target
            : ($todo->portal_id ? self::TARGET_PORTAL : self::TARGET_OWNER);
    }

    /**
     * Soruyu açar (önceki cevabı temizler: aksi halde iş anında "cevaplanmış" görünür). Satır kilitlenir: aynı işe
     * eşzamanlı iki soru aynı sürümü alamaz. `$allowedStatuses` verilirse iş kilit altında o durumlardan birinde
     * olmalıdır. `$target`: portal | owner | null (varsayılan kural). `$images`: DecisionImages::store çıktısı (dosyalar
     * işlemden ÖNCE yazılmıştır). Dönüş: soru açıldı mı.
     */
    public function open(Todo $todo, string $question, array $options, ?string $sessionId, ?array $allowedStatuses = null,
        ?string $target = null, ?array $images = null): bool
    {
        $options = array_values($options);
        if ($target !== null && ! in_array($target, [self::TARGET_PORTAL, self::TARGET_OWNER], true)) {
            throw new \InvalidArgumentException('Geçersiz karar hedefi.');
        }

        return DB::transaction(function () use ($todo, $question, $options, $sessionId, $allowedStatuses, $target, $images) {
            $t = Todo::query()->lockForUpdate()->find($todo->id);
            if (! $t || ($allowedStatuses !== null && ! in_array($t->status, $allowedStatuses, true))) {
                return false;
            }
            $eski = (array) ($t->decision_images ?? []);
            $t->forceFill([
                'status' => 'decision',
                'decision_question' => $question,
                'decision_options' => $options ?: null,
                'decision_session_id' => $sessionId,
                'decision_requested_at' => now(),
                'decision_answer' => null,
                'decision_answered_at' => null,
                'decision_answered_tg_user_id' => null,
                'decision_version' => (int) $t->decision_version + 1,
                'decision_target' => $target,
                'decision_images' => $images ?: null,
            ])->save();
            // Eski sorunun görselleri işlem bittikten SONRA silinir (işlem içinde dosya aktarımı yok); yeni listede olanlar kalır
            $kalan = array_column((array) $images, 'path');
            $silinecek = array_values(array_filter($eski, fn ($m) => is_array($m) && ! in_array($m['path'] ?? null, $kalan, true)));
            if ($silinecek) {
                DB::afterCommit(fn () => app(DecisionImages::class)->delete($silinecek));
            }
            $todo->setRawAttributes($t->getAttributes(), true);

            return true;
        });
    }

    /**
     * Cevabı yazar. `$version` verilirse soru o sürümde olmalı. `$telegramUserId`: cevabı Telegram'dan veren kişi.
     * `$by`: cevaplayanın rolü (`owner` sahip ya da `portal`). Portal, sahibe yönelen soruyu cevaplayamaz (FORBIDDEN).
     *
     * @return array{0: bool, 1: string, 2: string} [yazıldı mı, kod, kısa metin]
     */
    public function answer(Todo $todo, string $answer, string $author, ?int $version = null, ?int $telegramUserId = null,
        string $by = self::TARGET_OWNER): array
    {
        return DB::transaction(function () use ($todo, $answer, $author, $version, $telegramUserId, $by) {
            $t = Todo::query()->lockForUpdate()->find($todo->id);
            if (! $t || $t->status !== 'decision') {
                return [false, self::NOT_WAITING, 'Bu görev karar beklemiyor.'];
            }
            if ($by !== self::TARGET_OWNER && self::target($t) === self::TARGET_OWNER) {
                return [false, self::FORBIDDEN, 'Bu kararı proje sahibi verir.'];
            }
            if ($version !== null && $version !== (int) $t->decision_version) {
                return [false, self::STALE, 'Bu soru yenilendi; son gelen mesajdaki düğmeleri kullanın.'];
            }
            if ($t->decision_answer !== null) {
                return [false, self::ALREADY_ANSWERED, 'Bu karar zaten verildi: '.Str::limit((string) $t->decision_answer, 120)];
            }

            $t->forceFill([
                'decision_answer' => $answer,
                'decision_answered_at' => now(),
                'decision_answered_tg_user_id' => $telegramUserId,
            ])->save();
            // Sahibe yönelen sorunun cevabı ayrı önekle yazılır: portal bu yorumu metinsiz gösterir (Astra, 05.11.2026).
            $onek = self::target($t) === self::TARGET_OWNER ? self::OWNER_ANSWER_PREFIX : '✅ Karar: ';
            $t->comments()->create(['body' => $onek.$answer, 'author' => Str::limit($author, 150, '')]);
            // Döngüsel bağımlılık olmasın diye kurucuya değil çağrı anında çözülür (EstimateService bu sınıfı kullanır)
            app(\App\Services\Estimates\EstimateService::class)->onDecisionAnswered($t, $answer, $author);
            $todo->setRawAttributes($t->getAttributes(), true);

            return [true, self::SAVED, 'Kararınız kaydedildi. Runner sırası gelince işe kaldığı yerden devam eder.'];
        });
    }
}
