<?php

namespace App\Console\Commands;

use App\Services\AgentSessions\AgentEvents;
use Illuminate\Console\Command;

/**
 * Oturum süresi süpürmesi (docs/IS-SURESI.md bölüm 7): `acik_tur_saat`'ten uzun süredir olay almayan açık turu
 * BELİRSİZ kapatır (faturalanmaz) ve kapanmış ama deftere yazılamamış turu yazar. Tekrar koşulabilir.
 */
class OturumSuresiSupur extends Command
{
    protected $signature = 'oturum-suresi:supur';

    protected $description = 'Tur sonu gelmeyen eski oturum turlarını belirsiz kapatır, eksik süre kaydını yazar';

    public function handle(AgentEvents $events): int
    {
        [$closed, $written] = $events->sweep();
        $this->info("Belirsiz kapanan tur: {$closed} · yazılan tur: {$written}");

        return self::SUCCESS;
    }
}
