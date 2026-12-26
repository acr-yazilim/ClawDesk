<?php

/**
 * İstem işi (docs/ISTEM-ISI.md): araçsız, tek turlu model çağrısı. Okul gibi bir istemci işi `dak_` anahtarıyla açar
 * (`POST /api/istem/isler`), runner istem projesinde `POST /api/dev/claim` ile alır ve sonucu iş anahtarıyla (`dpi_…`)
 * teslim eder. Claw içeriği yorumlamaz; yalnız saklar, kiralar ve sonucu kabul eder.
 *
 * Bayrak kapalıyken `/api/istem` 404, istem projesinde claim 404 döner ve `istem:bakim` hiçbir şey yapmaz.
 */
return [
    'enabled' => (bool) env('ISTEM_ISLERI', false),

    // Kira: runner claude koşarken renew_seconds aralıkla yeniler (iş kirasıyla aynı süreler)
    'lease_minutes' => 10,
    'renew_seconds' => 60,

    // Açılan işte system + message toplamı (bayt) ve teslim edilen sonuç (bayt)
    'max_body_bytes' => 1048576,
    'max_result_bytes' => 524288,

    // Projede aynı anda en çok bekleyen (queued + running) iş
    'max_queued_per_project' => 200,

    // Projede son 24 saatte en çok açılan iş (aç/iptal döngüsüyle depo şişirilemesin); aşılırsa 429 daily_limit
    'max_opens_per_day' => 2000,

    // expires_at verilmezse açılıştan bu kadar saat sonra iş verilmez (en çok 7 gün verilebilir)
    'default_expiry_hours' => 72,

    // Sınırlar (sonsuz harcama olmasın): model hatası, toplam alış, bir denemenin en uzun süresi
    'max_model_failures' => 3,
    'max_claims' => 6,
    'max_attempt_minutes' => 20,

    // Model hatasından sonra iş bu kadar dakika bekleyip sıraya döner (n. hata → n. değer; fazlası sonuncuyu kullanır)
    'backoff_minutes' => [5, 15, 45],

    // Saklama: içerik (system, message, result) ack'ten 7 gün sonra, her durumda açılıştan 14 gün sonra silinir
    'retention_after_ack_days' => 7,
    'retention_max_days' => 14,

    // Kuyruk uyarısı: açılıştan bu kadar dakika sonra bitmemiş iş varsa sahibine Telegram; en çok bu aralıkla tekrar
    'queue_alarm_minutes' => 30,
    'queue_alarm_repeat_minutes' => 60,

    // Sonuç listesinde (GET /api/istem/isler) tek yanıtta en çok bu kadar sonuç baytı; aşılırsa "more": true döner
    'list_budget_bytes' => 8388608,

    'allowed_models' => ['opus', 'sonnet'],
    'allowed_efforts' => ['low', 'medium', 'high', 'xhigh', 'max'],
    'allowed_outputs' => ['json', 'text'],

    // İstem işini yalnız bu yeteneği bildiren runner alır (X-Runner-Capabilities)
    'runner_capability' => 'prompt_v1',
];
