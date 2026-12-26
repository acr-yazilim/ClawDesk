<?php

namespace App\Services\Telegram;

/**
 * Telegram'dan gelen bir mesajın ya da düğme basışının KİMDEN ve HANGİ SOHBETTEN geldiği (04.11.2026).
 *
 * Telegram güncellemesinde iki ayrı kimlik vardır: sohbet (`chat.id`, grup olabilir) ve kişi (`from.id`). Yetki
 * kararı yalnız sohbete bakarsa gruptaki herkes basabilir. Bu sınıf ikisini birlikte taşır; yetkiyi
 * TelegramIdentity verir.
 *
 * Değerler doğrulanmış biçimdedir: kimlik rakam değilse boş dize olur ve hiçbir yetki denetiminden geçmez.
 */
final class TelegramPress
{
    private const NAME_MAX = 60;

    public function __construct(
        public readonly string $chatId,
        public readonly string $chatType,
        public readonly string $fromId,
        public readonly string $fromName,
    ) {}

    /** callback_query: sohbet mesajın sohbetidir, kişi basandır. */
    public static function fromCallback(array $cb): self
    {
        return self::make((array) ($cb['message']['chat'] ?? []), (array) ($cb['from'] ?? []));
    }

    /** message: sohbet mesajın sohbetidir, kişi yazandır. */
    public static function fromMessage(array $message): self
    {
        return self::make((array) ($message['chat'] ?? []), (array) ($message['from'] ?? []));
    }

    /**
     * Özel sohbet ve kişi sohbetin kendisi mi? Telegram'da özel sohbetin kimliği karşıdaki kişinin kimliğidir; grup ve
     * kanalda bu eşitlik yoktur.
     */
    public function isPrivateSelf(): bool
    {
        return $this->chatType === 'private' && $this->fromId !== '' && $this->fromId === $this->chatId;
    }

    /** Kayıtta görünen ad: "Ad Soyad (123)". Ad yalnız görüntüdür, yetki kimlikten gelir. */
    public function label(): string
    {
        return $this->fromName !== '' ? "{$this->fromName} ({$this->fromId})" : $this->fromId;
    }

    private static function make(array $chat, array $from): self
    {
        $name = trim(((string) ($from['first_name'] ?? '')).' '.((string) ($from['last_name'] ?? '')));
        // Denetim kaydına giden ad: kontrol karakteri yok, boyu sınırlı
        $name = mb_substr(trim((string) preg_replace('/[\p{C}]+/u', ' ', $name)), 0, self::NAME_MAX);

        return new self(
            self::id($chat['id'] ?? null, signed: true),
            is_string($chat['type'] ?? null) ? $chat['type'] : '',
            self::id($from['id'] ?? null, signed: false),
            $name,
        );
    }

    private static function id(mixed $value, bool $signed): string
    {
        if (! is_int($value) && ! is_string($value)) {
            return '';
        }
        $value = (string) $value;

        // Telegram kimlikleri 52 biti geçmez (en çok 16 hane): PHP tamsayısına kayıpsız sığar
        return preg_match($signed ? '/^-?[1-9][0-9]{0,15}\z/' : '/^[1-9][0-9]{0,15}\z/', $value) ? $value : '';
    }
}
