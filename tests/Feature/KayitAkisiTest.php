<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kayıt akışı (yeni kayıt sayfası, 05.11.2026): Telegram ayarı eksik ya da ulaşılamaz olsa da
 * kayıt 200 döner. Önceden ayar boşken TelegramService kurucusu TypeError fırlatıyor,
 * `catch (\Exception)` yakalamıyor, kullanıcı açıldığı hâlde ekrana 500 dönüyordu.
 */
class KayitAkisiTest extends TestCase
{
    use RefreshDatabase;

    private function kayit(string $email)
    {
        return $this->postJson('/api/admin/register', [
            'name' => 'Deneme Kayıt',
            'email' => $email,
            'password' => 'abcdef12',
            'password_confirmation' => 'abcdef12',
            'accepted_terms' => true,
        ]);
    }

    public function test_telegram_ayari_yokken_kayit_basarili(): void
    {
        Http::preventStrayRequests();
        config(['services.telegram.bot_token' => null, 'services.telegram.admin_chat_id' => null]);

        $this->kayit('kayit-ayarsiz@acr-claw.test')
            ->assertOk()
            ->assertJsonPath('user.email', 'kayit-ayarsiz@acr-claw.test');

        $this->assertAuthenticated('web');
        $this->assertSame('free', User::where('email', 'kayit-ayarsiz@acr-claw.test')->value('subscription_plan'));
        Http::assertNothingSent();
    }

    public function test_telegram_ulasilamasa_da_kayit_basarili(): void
    {
        config([
            'services.telegram.bot_token' => '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw',
            'services.telegram.admin_chat_id' => '999',
        ]);
        Http::fake(fn () => throw new \RuntimeException('Telegram ulaşılamıyor'));

        $this->kayit('kayit-ulasilamaz@acr-claw.test')->assertOk();
    }

    public function test_telegram_ayarliyken_yeni_uye_bildirimi_gider(): void
    {
        config([
            'services.telegram.bot_token' => '123456:PLATFORMTOKENabcdefghijklmnopqrstuvw',
            'services.telegram.admin_chat_id' => '999',
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $this->kayit('kayit-bildirim@acr-claw.test')->assertOk();

        Http::assertSent(fn ($r) => $r['chat_id'] === '999' && str_contains($r['text'], 'New User Registered'));
    }
}
