<?php

/**
 * Zamanlı yönetim modülü (18.10.2026) — tasarım: docs/ZAMANLI-YONETIM.md.
 *
 * Kullanıcı panelde zamanlı görev tanımlar. Zamanı gelince ya yalnız Telegram
 * hatırlatması gider (yapay zekâ çalışmaz) ya da projede bir iş (todo) açılır ve
 * o projeyi sunan runner işi alır. Bayrak KAPALI varsayılanlıdır: kapalıyken
 * tetikleyici hiçbir şey yapmaz, panel uçları 404 döner.
 */
return [
    'enabled' => (bool) env('ZAMANLI_GOREVLER', false),

    // Panelde seçilmezse görevin saat dilimi
    'default_timezone' => 'Europe/Istanbul',

    // Yinelenen görevde iki tetik arası en kısa süre (dakika) — Telegram'ı ve
    // kuyruğu sele boğmamak için.
    'min_interval_minutes' => 60,

    // Bir kullanıcının en çok görev sayısı
    'max_tasks_per_user' => 100,

    // Tetikleyicinin bir dakikada işlediği en çok kayıt (her geçiş için)
    'batch' => 100,

    // "Yaptım" basılmayan hatırlatma en çok kaç kez gönderilir (ilk gönderim dahil).
    // Kullanıcının kendi istediği ertelemeler bu sınıra takılmaz.
    'max_reminders' => 3,

    // Telegram gönderimi başarısızsa sonraki dakikalarda en çok kaç deneme
    'max_delivery_attempts' => 3,

    // Runner işi bu kadar dakika alınmazsa sahibine uyarı; sonra en sık bu aralıkla
    'pickup_alert_after_minutes' => 15,
    'pickup_alert_repeat_minutes' => 60,

    // Sonuç mesajında son yorumun en çok kaç karakteri gösterilir
    'result_excerpt_chars' => 1500,
];
