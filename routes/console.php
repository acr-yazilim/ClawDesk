<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// storage/logs her düğümde YEREL (11.10.2026: JuiceFS kalktı; eskiden paylaşımlı /_logs + onOneServer). Her düğüm
// kendi hostname'li dosyasına yazar ve kendi günlüğünü analiz eder → onOneServer YOK (olsaydı seçilmeyen düğümün
// hataları hiç analiz edilmezdi). Komut içindeki düğüm başına Cache::lock üst üste binen koşuları engeller.
Schedule::command('logs:analyze')->everyFiveMinutes();

// Runner bekçisi — Mac'teki runner susarsa (nabız 15 dk bayat) ve bekleyen iş
// varsa Telegram uyarısı; ayrıca 3 saattir kıpırdamayan in_progress işleri bildirir.
// onOneServer ZORUNLU: active-active iki node aynı uyarıyı iki kez göndermesin.
Schedule::command('runner:watchdog')->everyFiveMinutes()
    ->onOneServer();

// Zamanlı yönetim (18.10.2026, docs/ZAMANLI-YONETIM.md) — zamanı gelen görevlerden tur
// üretir ve Telegram mesajlarını gönderir. onOneServer ZORUNLU: iki düğüm aynı turu ve
// aynı hatırlatmayı iki kez göndermesin. Bayrak kapalıyken (ZAMANLI_GOREVLER) komut boş döner.
Schedule::command('zamanli:tetikle')->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10);

// İş kirası (19.10.2026, docs/IS-KIRASI.md) — süresi dolan kirayı kapatır, yarım işi sahibine
// sorar. onOneServer ZORUNLU: aynı kira iki düğümde iki kez bildirilmesin.
Schedule::command('runner:kira-tara')->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10);

// Kısa portal erişimleri (27.10.2026, docs/PORTAL-WIDGET.md "Kısa erişim") — süresi ya da kapanışı 7 günden eski kayıtlar
// silinir. onOneServer: iki düğüm aynı silmeyi iki kez yapmasın.
Schedule::command('portal:erisim-temizle')->dailyAt('04:15')
    ->onOneServer();

// İş süresi uzlaştırması (28.10.2026, docs/IS-SURESI.md bölüm 6) — yazılamamış süre kaydını tamamlar; tekrar koşulabilir.
// onOneServer: iki düğüm aynı anda koşmasın (kayıt tekil olsa da gereksiz yük).
Schedule::command('is-suresi:uzlastir')->dailyAt('03:40')
    ->onOneServer();

// Oturum süresi (docs/IS-SURESI.md bölüm 7): tur sonu gelmeyen eski turu belirsiz kapatır, yazılamamış turu yazar.
Schedule::command('oturum-suresi:supur')->everyFifteenMinutes()
    ->onOneServer();

// İstem işi (12.12.2026, docs/ISTEM-ISI.md): süresi dolan kira, süresi geçen iş, saklama süresi, kuyruk uyarısı.
// onOneServer ZORUNLU: aynı uyarı iki düğümde iki kez gitmesin. Bayrak kapalıyken (ISTEM_ISLERI) komut boş döner.
Schedule::command('istem:bakim')->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10);
