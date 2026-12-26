<?php

namespace Tests\Unit;

use App\Services\Telegram\TelegramPress;
use PHPUnit\Framework\TestCase;

/** Telegram güncellemesinden sohbet ve kişi kimliğini okuma (docs/IS-SURESI.md bölüm 5 madde 3). DB'siz. */
class TelegramPressTest extends TestCase
{
    private function cb(mixed $chatId, mixed $fromId, ?string $type = 'private', array $from = []): TelegramPress
    {
        return TelegramPress::fromCallback([
            'from' => array_merge(['id' => $fromId], $from),
            'message' => ['chat' => array_filter(['id' => $chatId, 'type' => $type], fn ($v) => $v !== null)],
        ]);
    }

    public function test_private_chat_of_the_same_person_is_self(): void
    {
        $p = $this->cb(4242, 4242);
        $this->assertSame(['4242', 'private', '4242'], [$p->chatId, $p->chatType, $p->fromId]);
        $this->assertTrue($p->isPrivateSelf());
        $this->assertTrue($this->cb('4242', '4242')->isPrivateSelf(), 'dize kimlik de olur');
    }

    public function test_group_other_person_or_missing_type_is_not_self(): void
    {
        $this->assertFalse($this->cb(-100500, 4242, 'supergroup')->isPrivateSelf());
        $this->assertFalse($this->cb(4242, 5151)->isPrivateSelf());
        $this->assertFalse($this->cb(4242, 4242, null)->isPrivateSelf());
        $this->assertFalse($this->cb(4242, 4242, 'channel')->isPrivateSelf());
    }

    public function test_ids_are_strict_and_fit_php_int(): void
    {
        $this->assertSame('9999999999999999', $this->cb(1, '9999999999999999')->fromId, '16 hane geçer');
        $this->assertSame('', $this->cb(1, '12345678901234567')->fromId, '17 hane geçmez');
        $this->assertSame('', $this->cb(1, "4242\n")->fromId, 'satır sonu geçmez');
        $this->assertSame('', $this->cb(1, '-4242')->fromId, 'kişi kimliği negatif olamaz');
        $this->assertSame('', $this->cb(1, '04242')->fromId, 'baştaki sıfır geçmez');
        foreach ([true, 4242.0, ['x'], null, ''] as $bad) {
            $this->assertSame('', $this->cb(1, $bad)->fromId);
        }
        $this->assertSame('-1001234567890', $this->cb(-1001234567890, 1, 'supergroup')->chatId, 'grup kimliği negatif olabilir');
        $this->assertFalse($this->cb(4242, '')->isPrivateSelf(), 'kişisiz basış hiçbir zaman kendisi değildir');
    }

    public function test_label_is_clean_and_bounded(): void
    {
        $p = $this->cb(7, 7, 'private', ['first_name' => "Ali\n\u{202E}<b>", 'last_name' => str_repeat('x', 200)]);
        $this->assertStringNotContainsString("\n", $p->label());
        $this->assertStringNotContainsString("\u{202E}", $p->label());
        $this->assertLessThanOrEqual(60, mb_strlen($p->fromName));
        $this->assertStringEndsWith('(7)', $p->label());
        $this->assertSame('7', $this->cb(7, 7)->label(), 'adsız kişi yalnız kimlikle görünür');
    }
}
