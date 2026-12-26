<?php

namespace App\Console\Commands;

use App\Services\Leases\LeaseService;
use Illuminate\Console\Command;

/**
 * Süresi dolan iş kiralarını kapatır (docs/IS-KIRASI.md 3.3) — her dakika, TEK düğümde.
 *
 * Runner kaybolduysa (bilgisayar kapandı, bağlantı koptu) kira yenilenmez; iş
 * kendiliğinden yeniden sıraya GİRMEZ, `decision` olur ve sahibine Telegram'dan sorulur.
 * Bayrak kapalıyken (RUNNER_KIRA) hiçbir şey yapmaz.
 */
class KiraTara extends Command
{
    protected $signature = 'runner:kira-tara';

    protected $description = 'Süresi dolan iş kiralarını kapatır, yarım kalan işi sahibine sorar.';

    public function handle(LeaseService $leases): int
    {
        if (! LeaseService::enabled()) {
            $this->line('İş kirası kapalı (RUNNER_KIRA).');

            return self::SUCCESS;
        }

        $this->info('Kapanan kira: '.$leases->expireStale());

        return self::SUCCESS;
    }
}
