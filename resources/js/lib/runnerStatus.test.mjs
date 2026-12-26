// node --test resources/js/lib/runnerStatus.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { stateLabel, timeAgo, clampMinutes, telegramSummary } from './runnerStatus.js'

const NOW = Date.parse('2026-09-23T12:00:00Z')

test('durum etiketleri', () => {
    assert.equal(stateLabel('online').text, 'Çalışıyor')
    assert.equal(stateLabel('silent').tone, 'amber')
    assert.equal(stateLabel('never').text, 'Henüz bağlanmadı')
    assert.equal(stateLabel('bilinmeyen').text, 'Henüz bağlanmadı', 'bilinmeyen durum güvenli varsayılana düşer')
})

test('timeAgo', () => {
    assert.equal(timeAgo(null, NOW), 'hiç')
    assert.equal(timeAgo('çöp', NOW), 'hiç')
    assert.equal(timeAgo('2026-09-23T11:59:40Z', NOW), 'az önce')
    assert.equal(timeAgo('2026-09-23T11:57:00Z', NOW), '3 dk önce')
    assert.equal(timeAgo('2026-09-23T10:00:00Z', NOW), '2 sa önce')
    assert.equal(timeAgo('2026-09-19T12:00:00Z', NOW), '4 gün önce')
    assert.equal(timeAgo('2026-09-23T12:05:00Z', NOW), 'az önce', 'saat kayması negatif göstermez')
})

test('clampMinutes', () => {
    assert.equal(clampMinutes('30'), 30)
    assert.equal(clampMinutes(2), 5)
    assert.equal(clampMinutes(999), 240)
    assert.equal(clampMinutes('abc'), 15)
    assert.equal(clampMinutes(''), 15)
})

test('telegramSummary', () => {
    assert.match(telegramSummary(null), /bağlı değil/)
    assert.equal(telegramSummary({ linked: true, mode: 'own', bot_username: 'benim_bot' }), 'Kendi botunuz (@benim_bot) ile bağlı.')
    assert.equal(telegramSummary({ linked: true, mode: 'platform', bot_username: 'acrclaw_bot' }), 'Platform botu (@acrclaw_bot) ile bağlı.')
    assert.match(telegramSummary({ linked: false, admin_fallback: true }), /yönetici/)
    assert.match(telegramSummary({ linked: false, admin_fallback: false }), /gönderilmez/)
})
