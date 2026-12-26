<?php

/**
 * İş süresi ve süre tahmini (docs/IS-SURESI.md; Aydın kararları 28.10.2026).
 *
 * Paket portalında (client_portals.estimate_required) iş önce salt-okur bir TAHMİN TURUNDAN geçer; müşteri tahmini
 * kabul edince asıl iş başlar. Paketten ölçülen süre düşer; tahminin `tolerans` fazlasına kadarı kendiliğinden,
 * üstü ACR (proje sahibi) onaylarsa düşer.
 */
return [
    // Tavan = tahmin × (1 + tolerans). Aydın: %50.
    'tolerans' => (float) env('IS_SURESI_TOLERANS', 0.5),

    // Ajanın verebileceği tahmin aralığı (dakika)
    'tahmin_en_az_dakika' => 5,
    'tahmin_en_cok_dakika' => 2400,

    // Tahmin turunu yalnız bu yeteneği bildiren runner alır (X-Runner-Capabilities; runner 1.3.10+)
    'runner_yetenegi' => 'estimate',

    // Gece uzlaştırması: bu kadar gün geriye bakar
    'uzlastirma_gun' => 7,

    // Oturum süresi (bölüm 7; Aydın onayı 06.11.2026): doğrudan çalışan Claude Code ve Codex oturumlarının kancası
    // olay gönderir, süreyi sunucu hesaplar. Bayrak kapalıyken POST /api/sure/olaylar 404 döner.
    'oturum' => [
        'enabled' => (bool) env('OTURUM_SURESI', false),
        // İki olay arası bundan uzunsa ara sayılmaz (izin bekleme, kullanıcıyı bekleme, unutulan oturum)
        'bosluk_dakika' => (int) env('OTURUM_SURESI_BOSLUK_DAKIKA', 20),
        // Tur sonu olayı bu kadar saat gelmezse tur "belirsiz" kapanır (faturalanmaz)
        'acik_tur_saat' => (int) env('OTURUM_SURESI_ACIK_TUR_SAAT', 24),
        // Bir turun ölçülen süresi bundan uzunsa tur "belirsiz" sayılır (bozuk ya da şişmiş olay akışı)
        'tur_tavan_saat' => (int) env('OTURUM_SURESI_TUR_TAVAN_SAAT', 10),
        // Bundan eski olay kabul edilmez (yerel kuyrukta unutulmuş olay geçmiş ayı değiştirmesin)
        'en_eski_gun' => 7,
        // İstemci saati sunucudan bu kadar ilerideyse olay reddedilir
        'ileri_saat_saniye' => 300,
        // Bir istekte en çok olay
        'en_cok_olay' => 200,
        // Bir turda en çok olay (kanca dakikada en çok bir ara sinyal yollar; 10 saatlik tur ~600 olay)
        'tur_en_cok_olay' => 2000,
        // Anahtar başına dakikada en çok olay (istek sınırından ayrı)
        'dakikada_en_cok_olay' => (int) env('OTURUM_SURESI_DAKIKA_OLAY', 600),
    ],
];
