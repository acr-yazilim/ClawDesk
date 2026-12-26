<?php

/*
 * Yapay zekâ anahtarı + MCP (docs/MCP.md). Bayrak kapalıyken /api/mcp ve panel uçları 404 döner, bekleyen öneriler
 * onaylanamaz. Aydın (21.10.2026): runner'ı harekete geçiren yazmalar (iş, runner işi, yinelenen görev) Telegram'dan
 * tek dokunuşla onaylanır.
 */
return [
    'enabled' => (bool) env('MCP_AI', false),
    // Önerinin onay süresi; süre dolunca onaylanamaz
    'proposal_ttl_hours' => (int) env('MCP_AI_ONERI_SURESI_SAAT', 24),
    // Anahtar başına dakikadaki en çok MCP isteği
    'rate_per_minute' => (int) env('MCP_AI_DAKIKA', 60),
    'max_keys_per_user' => 10,
    // Kullanıcı başına aynı anda bekleyen en çok öneri (Telegram taşmasına karşı)
    'max_pending_proposals' => 20,
];
