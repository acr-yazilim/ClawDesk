<?php

namespace App\Services\Telegram;

use App\Models\ClientPortal;
use App\Models\TelegramContext;
use App\Models\TelegramDraft;
use App\Models\Todo;
use App\Services\Portal\PortalRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Telegram'dan yönetim T1 — portal kişisinin komutları (04.11.2026, docs/IS-SURESI.md bölüm 5 "Telegram'dan yönetim").
 *
 * Aydın: "bu bağlanan telegram acr-claw ve bu projeye bağlandığımızı nasıl anlayacağız ... telegramdan yönetebilmek
 * istiyorum" (portal sayfasında yaptığı gibi).
 *
 *   • Yalnız özel sohbet ve portalı bağlayan kişi (TelegramIdentity). Bir kişi birden çok portala bağlı olabilir.
 *   • /durum (ya da kodsuz /start, /yardim, tanınmayan mesaj): bu sohbetin bağlı olduğu proje ve portallar, seçili olan.
 *   • /portal: seçim düğmeleri. Seçim (sohbet + kişi) başına saklanır ama YETKİ DEĞİLDİR: her işlemde yeniden denetlenir.
 *   • /isler [sayfa]: seçili portalın talepleri (10'ar).
 *   • /yeni <metin>: önce önizleme (proje, portal, metin, "sahip onayı bekleyecek"); "Gönder" tek seferlik. Hedef
 *     önizlemede dondurulur: sonradan /portal değişse de taslak kendi portalına gider. Talep PortalRequests'ten geçer.
 *   • Düğme verisi "tp:<portal>:<imza>" ve "ty:<taslak>:<g|v>:<imza>"; imza (HMAC, 32 hane) sohbeti ve kişiyi kapsar.
 *   • Runner'a doğrudan emir yoktur: emir talep olarak gider, sahibin onayından sonra runner alır.
 */
class TelegramCommands
{
    public const PAGE = 10;

    public const DRAFT_MINUTES = 10;

    public const MAX_TEXT = 3000;

    public const CARD_MAX = 20;

    private const STATUS = [
        'open' => 'Sırada', 'in_progress' => 'Çalışılıyor', 'decision' => 'Karar bekliyor',
        'review' => 'İncelemede', 'done' => 'Bitti', 'closed' => 'Kapandı',
    ];

    public function __construct(
        private TelegramIdentity $identity,
        private PortalRequests $requests,
    ) {}

    public static function isOurs(string $data): bool
    {
        return str_starts_with($data, 'tp:') || str_starts_with($data, 'ty:');
    }

    /**
     * Kişinin bağlı ve açık portalları (kimlik denetimiyle).
     *
     * @return Collection<int, ClientPortal>
     */
    public function portals(TelegramPress $press): Collection
    {
        if (! $press->isPrivateSelf()) {
            return collect();
        }

        return ClientPortal::with('project')
            ->where('telegram_chat_id', $press->chatId)
            ->where('telegram_user_id', $press->fromId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (ClientPortal $p) => $p->project !== null && $this->identity->isPortalPerson($p, $press))
            ->values();
    }

    /**
     * Gelen mesaj. Dönüş: [html, ?reply_markup] ya da null (kişi hiçbir portala bağlı değil: çağıran eski karşılamayı
     * yazar).
     */
    public function handleMessage(TelegramPress $press, string $text): ?array
    {
        $portals = $this->portals($press);
        if ($portals->isEmpty()) {
            return null;
        }
        [$cmd, $arg] = $this->parse($text);

        return match ($cmd) {
            '/portal' => $this->portalMenu($press, $portals),
            '/isler' => $this->listTodos($press, $portals, $arg),
            '/yeni' => $this->draft($press, $portals, $arg),
            '/durum', '/start', '/yardim', '/help' => [$this->card($press, $portals), null],
            '' => $this->freeText($press, $portals, $arg),
            default => [$this->card($press, $portals, unknown: true), null],
        };
    }

    /** Düğme basışı. Dönüş: [uygulandı mı, kısa metin, ?sohbete yeni mesaj html]. */
    public function handleCallback(TelegramPress $press, string $data): array
    {
        if (preg_match('/^tp:(\d{1,12}):([a-f0-9]{32})\z/', $data, $m)) {
            return $this->selectPortal($press, (int) $m[1], $m[2]);
        }
        if (preg_match('/^ty:(\d{1,12}):([gv]):([a-f0-9]{32})\z/', $data, $m)) {
            return $this->decideDraft($press, (int) $m[1], $m[2], $m[3]);
        }

        return [false, 'Geçersiz düğme.', null];
    }

    // ── Kart ve seçim ────────────────────────────────────────────────────────

    private function card(TelegramPress $press, Collection $portals, bool $unknown = false): string
    {
        $selected = $this->selected($press, $portals);
        $lines = array_map(fn (ClientPortal $p) => '• '.$this->label($p).($selected?->id === $p->id ? ' ✅ <i>seçili</i>' : ''),
            $portals->take(self::CARD_MAX)->all());
        if ($portals->count() > self::CARD_MAX) {
            $lines[] = '… ve '.($portals->count() - self::CARD_MAX).' portal daha (/portal)';
        }
        $head = $unknown ? "Komutu anlayamadım. Bu sohbette şunları kullanabilirsiniz.\n\n" : '';

        return $head."🔗 <b>ACR-Claw'a bağlı</b>\nBu sohbet şu portallara bağlı:\n".implode("\n", $lines)."\n\n"
            .($selected === null ? "⚠️ Önce /portal ile bir portal seçin.\n\n" : '')
            ."<b>Komutlar</b>\n/isler — seçili portalın talepleri\n/yeni &lt;metin&gt; — yeni talep (önce önizleme)\n"
            ."/portal — portal seç\n/durum — bu kart\n\n"
            .'Talepler proje sahibinin onayından sonra işlenir. Sorular ve onaylar buraya düğmeyle gelir.';
    }

    private function portalMenu(TelegramPress $press, Collection $portals): array
    {
        $selected = $this->selected($press, $portals);
        $rows = array_map(fn (ClientPortal $p) => [[
            'text' => Str::limit(strip_tags($this->label($p)), 60).($selected?->id === $p->id ? ' ✅' : ''),
            'callback_data' => 'tp:'.$p->id.':'.$this->sign("tp:{$p->id}", $press),
        ]], $portals->all());

        return ['Hangi portal adına çalışalım?', ['inline_keyboard' => $rows]];
    }

    private function selectPortal(TelegramPress $press, int $portalId, string $sig): array
    {
        if (! hash_equals($this->sign("tp:{$portalId}", $press), $sig)) {
            return [false, 'Geçersiz düğme.', null];
        }
        $portal = $this->portals($press)->firstWhere('id', $portalId);
        if (! $portal) {
            return [false, 'Bu portal size bağlı değil.', null];
        }
        TelegramContext::updateOrCreate(['chat_id' => $press->chatId, 'tg_user_id' => (int) $press->fromId], ['portal_id' => $portal->id]);

        return [true, 'Seçili portal: '.Str::limit(strip_tags($this->label($portal)), 80), null];
    }

    /** Seçili portal: kayıtlı seçim hâlâ bağlıysa o; tek portal varsa o; yoksa null. */
    private function selected(TelegramPress $press, Collection $portals): ?ClientPortal
    {
        $ctx = TelegramContext::where('chat_id', $press->chatId)->where('tg_user_id', (int) $press->fromId)->first();
        $chosen = $ctx?->portal_id ? $portals->firstWhere('id', $ctx->portal_id) : null;

        return $chosen ?? ($portals->count() === 1 ? $portals->first() : null);
    }

    // ── /isler ───────────────────────────────────────────────────────────────

    private function listTodos(TelegramPress $press, Collection $portals, string $arg): array
    {
        $portal = $this->selected($press, $portals);
        if (! $portal) {
            return $this->portalMenu($press, $portals);
        }
        $page = max(1, (int) ($arg !== '' && ctype_digit($arg) ? $arg : 1));
        $total = $portal->todos()->count();
        $todos = $portal->todos()->orderByDesc('id')->skip(($page - 1) * self::PAGE)->take(self::PAGE)
            ->get(['id', 'title', 'status', 'approved', 'decision_answer']);
        $pages = max(1, (int) ceil($total / self::PAGE));
        if ($todos->isEmpty()) {
            return ['📭 '.$this->label($portal).($page > 1 ? " — {$page}. sayfada talep yok." : " — henüz talep yok.\nYeni talep: /yeni &lt;metin&gt;"), null];
        }
        $lines = $todos->map(fn (Todo $t) => '#'.$t->id.' · '.$this->statusLabel($t).' — '.e(Str::limit((string) $t->title, 70)))->all();

        return ['📋 <b>'.$this->label($portal)."</b> — talepler ({$page}/{$pages})\n\n".implode("\n", $lines)
            .($page < $pages ? "\n\nSonraki sayfa: /isler ".($page + 1) : ''), null];
    }

    private function statusLabel(Todo $t): string
    {
        if (! $t->approved && ! in_array($t->status, Todo::FINISHED_STATUSES, true)) {
            return '⏳ Onay bekliyor';
        }

        if ($t->decisionAnswered()) {
            return Todo::DECISION_ANSWERED_LABEL;
        }

        return self::STATUS[$t->status] ?? e((string) $t->status);
    }

    // ── /yeni ────────────────────────────────────────────────────────────────

    private function draft(TelegramPress $press, Collection $portals, string $text): array
    {
        $portal = $this->selected($press, $portals);
        if (! $portal) {
            return $this->portalMenu($press, $portals);
        }
        if ($text === '') {
            return ["Kullanım: /yeni &lt;talebinizin metni&gt;\nÖrnek: /yeni Kapı PART 2: askerin peşinden gidiyoruz…", null];
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            return ['Metin çok uzun (en çok '.self::MAX_TEXT.' harf). Uzun talebi portal sayfasından yazın.', null];
        }
        $d = TelegramDraft::create([
            'chat_id' => $press->chatId, 'tg_user_id' => (int) $press->fromId,
            'project_id' => $portal->project_id, 'portal_id' => $portal->id,
            'body' => $text, 'status' => TelegramDraft::PENDING, 'expires_at' => now()->addMinutes(self::DRAFT_MINUTES),
        ]);
        $html = "📝 <b>Yeni talep önizlemesi</b>\n".$this->label($portal)."\n\n".e($text)
            ."\n\n⏳ Gönderince talep proje sahibinin onayını bekler. Önizleme ".self::DRAFT_MINUTES.' dakika geçerli.';
        $kb = ['inline_keyboard' => [[
            ['text' => '✅ Gönder', 'callback_data' => "ty:{$d->id}:g:".$this->sign("ty:{$d->id}:g", $press)],
            ['text' => '✖️ Vazgeç', 'callback_data' => "ty:{$d->id}:v:".$this->sign("ty:{$d->id}:v", $press)],
        ]]];

        return [$html, $kb];
    }

    private function decideDraft(TelegramPress $press, int $id, string $action, string $sig): array
    {
        if (! hash_equals($this->sign("ty:{$id}:{$action}", $press), $sig)) {
            return [false, 'Geçersiz düğme.', null];
        }
        $draft = TelegramDraft::with(['portal.project', 'project'])->find($id);
        if (! $draft || $draft->chat_id !== $press->chatId || (string) $draft->tg_user_id !== $press->fromId) {
            return [false, 'Geçersiz düğme.', null];
        }
        // Hedef dondurulmuştur ama yetki güncel bağdan denetlenir (bağ kalktıysa ya da portal kapandıysa gönderilmez)
        if (! $draft->portal || ! $this->identity->isPortalPerson($draft->portal, $press) || ! $draft->project) {
            return [false, 'Bu portal artık size bağlı değil.', null];
        }

        if ($action === 'v') {
            $n = TelegramDraft::whereKey($id)->where('status', TelegramDraft::PENDING)->update(['status' => TelegramDraft::CANCELLED]);

            return $n === 1 ? [true, 'Vazgeçildi; talep açılmadı.', null] : [false, 'Bu önizleme zaten sonuçlandı.', null];
        }

        $portalId = (int) $draft->portal_id;
        $todo = DB::transaction(function () use ($id, $portalId) {
            // Kilit sırası portal → taslak: portal silme ile aynı (silme portalı kilitler, taslak satırını cascade siler).
            // Ters sıra iki işlemi birbirine bekletebilirdi (Astra, 04.11.2026).
            ClientPortal::query()->whereKey($portalId)->lockForUpdate()->first();
            $d = TelegramDraft::with(['portal', 'project'])->lockForUpdate()->find($id);
            if (! $d || $d->status !== TelegramDraft::PENDING || $d->expires_at->isPast()) {
                return null;
            }
            // Bağ kilitli portalda yeniden denetlenir: arada bağ kaldırıldı, başkasına bağlandı ya da portal kapandıysa açılmaz
            $todo = $this->requests->create($d->project, $d->portal, (string) $d->body, 'medium', [], 'telegram:'.$d->tg_user_id,
                fn (ClientPortal $p) => (string) $p->telegram_chat_id === $d->chat_id && (string) $p->telegram_user_id === (string) $d->tg_user_id);
            if (! $todo) {
                return null;
            }
            $d->forceFill(['status' => TelegramDraft::SENT, 'todo_id' => $todo->id])->save();
            // Sahibe haber dış çağrıdır: işlem bittikten SONRA
            DB::afterCommit(fn () => $this->requests->notifyOwner($d->project, $d->portal, $todo, 'Telegram'));

            return $todo;
        });
        if (! $todo) {
            return [false, 'Talep açılmadı: önizlemenin süresi dolmuş, zaten sonuçlanmış ya da portal bağı değişmiş. /yeni ile yeniden yazın.', null];
        }

        return [true, '✅ Talep #'.$todo->id.' açıldı.', "✅ <b>Talep #{$todo->id} açıldı</b>\n".$this->label($draft->portal)
            ."\n\nProje sahibinin onayını bekliyor. Durum: /isler"];
    }

    // ── Komutsuz serbest metin (T2) ──────────────────────────────────────────

    /**
     * Komutsuz yazılan metin ASLA kendiliğinden karar ya da talep olmaz (Codex, 04.11.2026): metin bir taslağa yazılır ve
     * bot sorar — "#id kararına cevap" (seçili portalın cevap bekleyen kararları), "yeni talep olarak aç", "vazgeç".
     * Hedef taslakta dondurulur.
     */
    private function freeText(TelegramPress $press, Collection $portals, string $text): array
    {
        $portal = $this->selected($press, $portals);
        if (! $portal) {
            return [$this->card($press, $portals, unknown: true), null];
        }
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
            return ['Mesaj boş ya da çok uzun (en çok '.self::MAX_TEXT.' harf).', null];
        }
        $d = TelegramDraft::create([
            'chat_id' => $press->chatId, 'tg_user_id' => (int) $press->fromId,
            'project_id' => $portal->project_id, 'portal_id' => $portal->id,
            'body' => $text, 'status' => TelegramDraft::PENDING, 'expires_at' => now()->addMinutes(self::DRAFT_MINUTES),
        ]);
        $rows = app(\App\Services\Decisions\DecisionReplies::class)->choiceButtons($press, $d);
        $rows[] = [['text' => '📝 Yeni talep olarak aç', 'callback_data' => "ty:{$d->id}:g:".$this->sign("ty:{$d->id}:g", $press)]];
        $rows[] = [['text' => '✖️ Vazgeç', 'callback_data' => "ty:{$d->id}:v:".$this->sign("ty:{$d->id}:v", $press)]];

        return ["💬 <b>Mesajınız</b>\n".$this->label($portal)."\n\n".e($text)."\n\n"
            .(count($rows) > 2 ? 'Bu mesaj bekleyen bir karara cevap mı, yoksa yeni bir talep mi?' : 'Yeni talep olarak açayım mı? (sahibin onayını bekler)')
            ."\nSeçim ".self::DRAFT_MINUTES.' dakika geçerli.', ['inline_keyboard' => $rows]];
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    /** "Proje · Portal" (MCP ile açılmış gömülü portalda projenin iç adı yazılmaz). */
    private function label(ClientPortal $p): string
    {
        // Telegram iletisi en çok 4096 harf: adlar kısaltılır
        $portal = e(Str::limit((string) ($p->name ?: 'portal'), 60));

        return $p->created_via === 'mcp' ? "<b>{$portal}</b>" : '<b>'.e(Str::limit((string) $p->project?->name, 60)).'</b> · '.$portal;
    }

    /** [komut, argüman]. "/yeni@BotAdi metin" biçimi de tanınır. */
    private function parse(string $text): array
    {
        $text = trim($text);
        if (! preg_match('/^(\/[a-z]+)(?:@[A-Za-z0-9_]+)?(?:\s+(.*))?\z/su', $text, $m)) {
            return ['', $text];
        }

        return [mb_strtolower($m[1]), trim($m[2] ?? '')];
    }

    private function sign(string $what, TelegramPress $press): string
    {
        return substr(hash_hmac('sha256', "{$what}:{$press->chatId}:{$press->fromId}", (string) config('app.key')), 0, 32);
    }
}
