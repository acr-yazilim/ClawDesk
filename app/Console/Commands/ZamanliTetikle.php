<?php

namespace App\Console\Commands;

use App\Services\ScheduledTasks\ScheduledTaskDelivery;
use App\Services\ScheduledTasks\ScheduledTaskEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Zamanlı yönetim tetikleyicisi — her dakika, TEK düğümde (routes/console.php).
 *
 * Önce zamanı gelen görevlerden tur üretir (ScheduledTaskEngine), sonra bekleyen
 * Telegram mesajlarını gönderir (ScheduledTaskDelivery). Bayrak kapalıyken
 * (`ZAMANLI_GOREVLER`) hiçbir şey yapmaz. Tasarım: docs/ZAMANLI-YONETIM.md.
 */
class ZamanliTetikle extends Command
{
    protected $signature = 'zamanli:tetikle';

    protected $description = 'Zamanı gelen zamanlı görevleri tetikler ve Telegram mesajlarını gönderir.';

    public function handle(ScheduledTaskEngine $engine, ScheduledTaskDelivery $delivery): int
    {
        if (! config('zamanli.enabled')) {
            $this->line('Zamanlı görevler kapalı (ZAMANLI_GOREVLER).');

            return self::SUCCESS;
        }

        $now = Carbon::now();
        $fired = $engine->fireDue($now);
        $sent = $delivery->deliverDue($now);

        $this->info("Tetiklenen: {$fired} · hatırlatma: {$sent['reminders']} · sonuç: {$sent['results']} · alınmadı uyarısı: {$sent['pickup_alerts']}");

        return self::SUCCESS;
    }
}
