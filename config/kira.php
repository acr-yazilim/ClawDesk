<?php

/**
 * Atomik iş alma / iş kirası (19.10.2026) — tasarım: docs/IS-KIRASI.md.
 *
 * Runner işi kendisi seçmez; sunucudan `POST /api/dev/claim` ile TEK işi kilitli alır
 * ve o işe özel geçici bir İŞ ANAHTARI (dpa_…) alır. Ajan bu anahtarla yalnız kendi
 * işine yazabilir; kira dolunca anahtar geçersizdir. Bayrak kapalıyken claim 404 döner
 * ve runner eski akışla çalışır.
 */
return [
    'enabled' => (bool) env('RUNNER_KIRA', false),

    // Kira süresi; runner claude koşarken renew_seconds aralıkla yeniler
    'lease_minutes' => 10,
    'renew_seconds' => 60,

    // Karar cevabı verilmiş işi önce son alan runner alır; başka runner bu kadar bekler
    'decision_preference_minutes' => 10,

    // Runner son görülme damgası en çok bu sıklıkla yazılır
    'presence_throttle_seconds' => 60,

    // Proje sahibinin seçebileceği en yüksek paralel iş sayısı
    'max_parallel_limit' => 50,
];
