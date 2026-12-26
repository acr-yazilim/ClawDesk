<?php

namespace App\Services\Decisions;

use App\Models\ClientPortal;
use App\Models\Project;
use App\Models\Todo;
use App\Services\Telegram\TelegramIdentity;
use App\Services\Telegram\TelegramPress;
use App\Services\TelegramApi;
use App\Services\UserNotifier;
use Illuminate\Support\Str;

/**
 * Karar sorusunu Telegram'dan seçenek düğmeleriyle sorar ve düğme basışını cevaba çevirir (docs/IS-SURESI.md "Karar").
 *
 * Kime gider (sorunun HEDEFİ, DecisionService::target; 04.11.2026):
 *   • Hedef sahip (ör. yayın onayı R7, runner kayboldu): portal işinde de sahibine düğmeli. Portal cevaplayamaz.
 *   • Portaldan gelen iş, portalın bağlı Telegram sohbetine (düğmeli). Kararın sahibi müşteridir.
 *   • Portal sohbeti yoksa: portalsız işte proje sahibine düğmeli; portallı işte sahibine yalnız haber + bağlantı
 *     (müşterinin kararını sahip düğmeyle vermez; gerekirse panelden verir).
 *   • Runner kayboldu sorusu (kira düzeni) sahibinindir: her zaman sahibine düğmeli.
 *   • Kendi botunu kullanan sahibe ve yönetici yedek sohbetine yalnız bağlantı gider: o kanallar düğmeyle yazamaz.
 *
 * Sorunun görselleri (DecisionImages) sorudan önce albüm olarak gider; görsel gitmezse soru yine gider.
 *
 * Düğme verisi "kr:<iş>:<sürüm>:<seçenek>:<o|p>:<imza>" (en çok 64 bayt). İmza (HMAC, APP_KEY) iş, karar sürümü,
 * seçenek, alıcı türü ve soru + seçenek + hedef + görsel özetini kapsar. Basan KİŞİ sohbeti bağlayan kişi olmalıdır, özel sohbette
 * (TelegramIdentity; 04.11.2026). Basanın Telegram kimliği cevapla birlikte kaydedilir. Cevap DecisionService'ten geçer:
 * tek seferlik, yeniden sorulan soruda eski düğme geçersiz.
 */
class DecisionTelegram
{
    public const OWNER = 'o';

    public const PORTAL = 'p';

    private const PREFIX = 'kr';

    private const BUTTON_TEXT = 48;

    public function __construct(
        private UserNotifier $notifier,
        private TelegramApi $api,
        private DecisionService $decisions,
        private TelegramIdentity $identity,
    ) {}

    // ── Gönderme ─────────────────────────────────────────────────────────────

    /** Ajanın sorduğu karar. Bildirim hatası kararı düşürmez. */
    public function notifyRequested(Project $project, Todo $todo): void
    {
        rescue(function () use ($project, $todo) {
            $portal = $todo->portal_id ? $todo->portal()->first() : null;
            $token = (string) config('services.telegram.bot_token');
            $toOwner = DecisionService::target($todo) === DecisionService::TARGET_OWNER;

            if (! $toOwner && $portal && $portal->is_active && $portal->isLinked() && $token !== '') {
                $chat = (string) $portal->telegram_chat_id;
                // Görseller eksik gittiyse düğme konmaz: görülmeyen görsel onaylanmasın (yalnız portal bağlantısı)
                $gorseller = $this->sendImages($token, $chat, $todo);
                $html = $this->requestedMessage($project, $todo, showProject: $portal->created_via !== 'mcp', imagesFailed: ! $gorseller);
                $link = url('/portal/'.$project->client_key.'/p/'.$portal->token);
                $mid = $this->api->sendMessageId($token, $chat, $html, $this->keyboard($todo, self::PORTAL, $link, $gorseller));
                // "Yanıtla" ile yazılı cevap için eşleme (DecisionReplies; T2)
                app(DecisionReplies::class)->recordQuestion($chat, $mid, $todo, self::PORTAL, $gorseller);

                return;
            }

            // Sahibe yönelen soru düğmeli (portal işinde de); portalın sorusunda sahibe yalnız haber + bağlantı
            $this->toOwner($project, $todo, $this->requestedMessage($project, $todo, showProject: true, forOwner: $toOwner && $todo->portal_id !== null),
                withOptions: $toOwner, images: $toOwner);
        }, report: false);
    }

    /** Runner kayboldu / işi bitirmeden bıraktı sorusu — sahibinindir. */
    public function notifyHandOff(Project $project, Todo $todo, string $html): void
    {
        rescue(fn () => $this->toOwner($project, $todo, $html, withOptions: true), report: false);
    }

    /** Portaldan (ya da portal sohbetinden) verilen kararı sahibine haber verir; bildirimi kapalı portalda gitmez. */
    public function informOwnerOfPortalAnswer(Project $project, Todo $todo, ClientPortal $portal, string $answer): void
    {
        if (! $portal->notify_owner) {
            return;
        }
        rescue(fn () => $this->notifier->notifyProjectOwner($project,
            "✅ <b>Karar verildi</b>\n\n"
            .'📌 <b>'.e($todo->title)."</b>\n"
            .'Proje: '.e($project->name)."\n"
            .'Portal: '.e($portal->name)."\n\n"
            .'💬 '.e($answer)
        ), report: false);
    }

    private function toOwner(Project $project, Todo $todo, string $html, bool $withOptions, bool $images = false): void
    {
        $owner = $project->effectiveOwner();
        if (! $owner) {
            return;
        }
        $channel = $this->notifier->channelFor($owner);
        if ($channel && $images && ! $this->sendImages($channel['token'], $channel['chat_id'], $todo)) {
            // Görseller eksik gitti: düğme konmaz, karar panelden (görülmeyen görsel onaylanmasın)
            $withOptions = false;
            $html .= "\n\n⚠️ Görseller Telegram'a gönderilemedi; panelden bakıp cevaplayın.";
        }
        $link = url('/admin/projects/'.$project->id);
        if ($channel && $withOptions && UserNotifier::buttonsAllowed($channel['mode'])) {
            // Sahibin kendi bağladığı sohbet: kimlikli gönderim + "yanıtla" eşlemesi (T2)
            $mid = $this->api->sendMessageId($channel['token'], $channel['chat_id'], $html, $this->keyboard($todo, self::OWNER, $link, true));
            app(DecisionReplies::class)->recordQuestion($channel['chat_id'], $mid, $todo, self::OWNER, true);

            return;
        }
        $this->notifier->deliver($owner, $html, fn (string $mode) => $this->keyboard($todo, self::OWNER, $link, false));
    }

    /**
     * Sorunun görselleri sohbete albüm olarak. Albüm en çok 10 görsel ve toplam ~20 MB: bellekte aynı anda yalnız bir
     * albüm durur. Dönüş: görselsiz soruda ya da hepsi gittiyse true; biri okunamadı ya da gitmediyse false.
     */
    private function sendImages(string $token, string $chatId, Todo $todo): bool
    {
        $images = app(DecisionImages::class);
        $n = count((array) ($todo->decision_images ?? []));
        $ok = true;
        $album = [];
        $bayt = 0;
        $gonder = function () use (&$album, &$bayt, &$ok, $token, $chatId) {
            if ($album !== []) {
                $ok = (bool) rescue(fn () => $this->api->sendPhotos($token, $chatId, $album), false, report: false) && $ok;
            }
            $album = [];
            $bayt = 0;
        };
        for ($i = 0; $i < $n; $i++) {
            $c = $images->contents($todo, $i);
            if ($c === null) {
                $ok = false;

                continue;
            }
            if ($album !== [] && (count($album) >= 10 || $bayt + strlen($c['bytes']) > 20 * 1024 * 1024)) {
                $gonder();
            }
            $album[] = ['bytes' => $c['bytes'], 'name' => $c['name']];
            $bayt += strlen($c['bytes']);
            unset($c);
        }
        $gonder();

        return $ok;
    }

    private function requestedMessage(Project $project, Todo $todo, bool $showProject, bool $forOwner = false, bool $imagesFailed = false): string
    {
        $text = "🤔 <b>Kararınız bekleniyor</b>\n\n"
            .'📌 <b>'.e($todo->title)."</b>\n"
            .($showProject ? 'Proje: '.e($project->name)."\n" : '')
            .($forOwner ? "🔒 Bu kararı proje sahibi olarak siz verirsiniz.\n" : '')
            ."\n❓ ".e(mb_strimwidth((string) $todo->decision_question, 0, 2000, '…'));
        $count = count((array) ($todo->decision_images ?? []));
        if ($count > 0) {
            $text .= $imagesFailed
                ? "\n\n⚠️ {$count} görsel Telegram'a gönderilemedi; bağlantıdan bakıp cevaplayın."
                : "\n\n🖼 {$count} görsel yukarıda (panel ve portalda da görünür).";
        }

        $options = $this->options($todo);
        if ($options) {
            $text .= "\n\n<b>Seçenekler:</b>\n".implode("\n", array_map(
                fn ($o, $i) => ($i + 1).'. '.e(mb_strimwidth($o, 0, 300, '…')), $options, array_keys($options)
            ));
        }

        return $text;
    }

    /** Seçenek düğmeleri (en çok 6) + panel/portal bağlantısı. `$withOptions` false: yalnız bağlantı. */
    private function keyboard(Todo $todo, string $audience, string $link, bool $withOptions): array
    {
        $rows = [];
        if ($withOptions) {
            foreach (array_slice($this->options($todo), 0, 6) as $i => $option) {
                $rows[] = [[
                    'text' => ($i + 1).'. '.mb_strimwidth($option, 0, self::BUTTON_TEXT, '…'),
                    'callback_data' => $this->callbackData($todo, $i, $audience),
                ]];
            }
        }
        if ($withOptions) {
            // Yazılı cevap (T2): düğme cevap değildir, "yanıt yazın" istemi açar
            $rows[] = [app(DecisionReplies::class)->writeButton($todo, $audience)];
        }
        $rows[] = [['text' => $withOptions ? '🔎 Panelde/portalda aç' : '🔎 Aç ve cevapla', 'url' => $link]];

        return ['inline_keyboard' => $rows];
    }

    // ── Düğme ────────────────────────────────────────────────────────────────

    public function callbackData(Todo $todo, int $index, string $audience): string
    {
        $version = (int) $todo->decision_version;

        return self::PREFIX.":{$todo->id}:{$version}:{$index}:{$audience}:".$this->sign($todo, $version, $index, $audience);
    }

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, self::PREFIX.':');
    }

    /** Platform botundan gelen düğme basışı. Dönüş: [cevap yazıldı mı, kısa metin]. */
    public function handleTelegramCallback(TelegramPress $press, string $data): array
    {
        if (! preg_match('/^'.self::PREFIX.':(\d{1,12}):(\d{1,9}):([0-5]):([op]):([a-f0-9]{16})$/', $data, $m)) {
            return [false, 'Geçersiz düğme.'];
        }
        [, $id, $version, $index, $audience, $sig] = $m;
        $todo = Todo::with(['project', 'portal'])->find((int) $id);
        if (! $todo) {
            return [false, 'Geçersiz düğme.'];
        }
        if ((int) $version !== (int) $todo->decision_version) {
            return [false, 'Bu soru yenilendi; son gelen mesajdaki düğmeleri kullanın.'];
        }
        if (! hash_equals($this->sign($todo, (int) $version, (int) $index, $audience), $sig)) {
            return [false, 'Geçersiz düğme.'];
        }
        if (! $this->pressedByRecipient($todo, $audience, $press)) {
            return [false, 'Bu düğme size ait değil.'];
        }
        $choice = $this->options($todo)[(int) $index] ?? null;
        if ($choice === null) {
            return [false, 'Geçersiz düğme.'];
        }

        $portal = $audience === self::PORTAL ? $todo->portal : null;
        // Bağ kilit altında yeniden denetlenir ve cevap aynı işlemde yazılır (DecisionReplies::answerLocked; Astra 05.11.2026)
        $replies = app(DecisionReplies::class);
        [$ok, $text] = $replies->answerLocked($press, $todo, $audience, $choice, (int) $version, $replies->author($press, $todo, $audience, written: false));
        if (! $ok) {
            return [false, $text];
        }

        if ($portal && $todo->project) {
            $this->informOwnerOfPortalAnswer($todo->project, $todo, $portal, $choice);
        }
        // Düğmeler kalkınca seçim sohbette görünsün
        rescue(fn () => $this->api->sendMessage((string) config('services.telegram.bot_token'), $press->chatId,
            '✅ <b>Karar kaydedildi:</b> '.e($choice)."\n📌 ".e($todo->title)."\nRunner sırası gelince iş kaldığı yerden sürecek."), report: false);

        return [true, '✅ Kaydedildi: '.Str::limit($choice, 80)];
    }

    /**
     * Basan kişi, mesajın gittiği yerin bağlı kişisi mi (portal: portalı bağlayan; sahip: kendi Telegram'ını bağlayan).
     * Sahibe yönelen soruya portal düğmesi geçmez (yetki ayrıca DecisionService::answer'da).
     */
    public function canAnswer(Todo $todo, string $audience, TelegramPress $press): bool
    {
        return $this->pressedByRecipient($todo, $audience, $press);
    }

    private function pressedByRecipient(Todo $todo, string $audience, TelegramPress $press): bool
    {
        if ($audience === self::PORTAL) {
            return DecisionService::target($todo) === DecisionService::TARGET_PORTAL
                && $this->identity->isPortalPerson($todo->portal, $press);
        }

        return $this->identity->isOwner($todo->project?->effectiveOwner(), $press);
    }

    /** Soru, seçenekler, hedef ve görsel özeti: biri değişirse eski düğme geçersiz (DecisionReplies de kullanır). */
    public static function contentHash(Todo $todo): string
    {
        $options = array_values(array_map('strval', array_filter((array) ($todo->decision_options ?? []), 'is_scalar')));

        return hash('sha256', (string) $todo->decision_question."\n".json_encode($options, JSON_UNESCAPED_UNICODE)
            ."\n".DecisionService::target($todo)."\n".DecisionImages::digest($todo->decision_images));
    }

    /** @return list<string> */
    private function options(Todo $todo): array
    {
        return array_values(array_map('strval', array_filter((array) ($todo->decision_options ?? []), 'is_scalar')));
    }

    private function sign(Todo $todo, int $version, int $index, string $audience): string
    {
        $content = self::contentHash($todo);

        return substr(hash_hmac('sha256', self::PREFIX.":{$todo->id}:{$version}:{$index}:{$audience}:{$content}", (string) config('app.key')), 0, 16);
    }
}
