// node --test resources/js/lib/zamanli.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { ZAMANLI_ETIKETI, zamanliMi, zamanliIpucu, zamanliKoru } from './zamanli.js'

test('durum değişince sunucu yanıtı alanı taşımasa da etiket korunur', () => {
    const z = { gorev: 'Haftalık rapor', an: '2026-10-25T17:40:00+00:00' }
    const eski = { id: 7, status: 'open', zamanli: z }
    assert.deepEqual(zamanliKoru(eski, { id: 7, status: 'in_progress' }), { id: 7, status: 'in_progress', zamanli: z })
    assert.deepEqual(zamanliKoru({ id: 8, zamanli: null }, { id: 8, status: 'done' }), { id: 8, status: 'done', zamanli: null })
    const yanitAlanli = { id: 7, status: 'done', zamanli: null }
    assert.equal(zamanliKoru(eski, yanitAlanli), yanitAlanli)              // yanıt alanı taşıyorsa ona dokunulmaz
    const yanit = { id: 9, status: 'done' }
    assert.equal(zamanliKoru({ id: 9 }, yanit), yanit)                      // eski nesnede alan yoksa (eski sunucu) aynen
    assert.equal(zamanliKoru(undefined, yanit), yanit)
    assert.equal(zamanliKoru(eski, undefined), undefined)
})

test('etiket yalnız zamanlı turdan doğan işte görünür', () => {
    assert.equal(ZAMANLI_ETIKETI, '⏰ Zamanlı')
    assert.equal(zamanliMi({ id: 1, zamanli: { gorev: 'Haftalık rapor', an: '2026-10-25T17:40:00+00:00' } }), true)
    assert.equal(zamanliMi({ id: 2, zamanli: null }), false)
    assert.equal(zamanliMi({ id: 3 }), false)   // eski sunucu yanıtı: alan yok
    assert.equal(zamanliMi(null), false)
})

test('ipucu görev adını ve turun İstanbul saatini söyler', () => {
    // 25.10.2026 17:40 UTC = 20:40 İstanbul (UTC+3)
    assert.equal(zamanliIpucu({ gorev: 'Kanal: haftalık rakip araştırması', an: '2026-10-25T17:40:00+00:00' }),
        'Zamanlı görevden açıldı · görev: Kanal: haftalık rakip araştırması · tur: 25.10.2026 20:40')
    assert.equal(zamanliIpucu({ gorev: 'Gece', an: '2026-10-25T21:05:00+00:00' }),
        'Zamanlı görevden açıldı · görev: Gece · tur: 26.10.2026 00:05')   // gece yarısını geçen tur ertesi gün
})

test('eksik ya da bozuk alan ipucunu bozmaz', () => {
    assert.equal(zamanliIpucu(null), '')
    assert.equal(zamanliIpucu({ gorev: null, an: null }), 'Zamanlı görevden açıldı')
    assert.equal(zamanliIpucu({ gorev: 'X', an: 'bozuk' }), 'Zamanlı görevden açıldı · görev: X')
})

// ── Plan / gecikme / sonraki (04.11.2026) ────────────────────────────────────
import { sureMetni, kisaAn, zamanParcalari, zamanliZaman, turZamani, GEC_ESIGI_DK } from './zamanli.js'

const SIMDI = new Date('2026-11-04T15:44:00Z')   // 04.11.2026 18:44 İstanbul
const metinler = parcalar => parcalar.map(p => p.metin)

test('süre en büyük iki birimle sade yazılır', () => {
    const dk = 60000
    assert.equal(sureMetni(0), "1 dk'dan az")
    assert.equal(sureMetni(59 * 1000), "1 dk'dan az")
    assert.equal(sureMetni(12 * dk), '12 dk')
    assert.equal(sureMetni(60 * dk), '1 saat')
    assert.equal(sureMetni(5 * 60 * dk + 10 * dk), '5 saat 10 dk')
    assert.equal(sureMetni(24 * 60 * dk), '1 gün')
    assert.equal(sureMetni((2 * 24 + 22) * 60 * dk + 4 * dk), '2 gün 22 saat')   // dakika düşer
    assert.equal(sureMetni(-5 * dk), "1 dk'dan az")                              // eksi süre sıfır sayılır
})

test('kısa an görevin saat diliminde, yıl yalnız farklıysa yazılır', () => {
    assert.equal(kisaAn(new Date('2026-11-01T17:40:00Z'), 'Europe/Istanbul', SIMDI), '01.11 20:40')
    assert.equal(kisaAn(new Date('2026-11-01T17:40:00Z'), 'UTC', SIMDI), '01.11 17:40')
    assert.equal(kisaAn(new Date('2025-12-31T22:30:00Z'), 'Europe/Istanbul', SIMDI), '01.01 01:30')     // 2026'ya düşer
    assert.equal(kisaAn(new Date('2025-12-31T20:30:00Z'), 'Europe/Istanbul', SIMDI), '31.12.2025 23:30')
})

test('alınmamış iş (#736): plan, gecikme ve sonraki çalışma', () => {
    const todo = { id: 736, status: 'open', completed_at: null, zamanli: {
        gorev: 'Kanal: haftalık rakip ve hoca araştırması', an: '2026-11-01T17:40:00+00:00',
        saat_dilimi: 'Europe/Istanbul', sonraki: '2026-11-08T17:40:00+00:00' } }
    const p = zamanliZaman(todo, SIMDI)
    assert.deepEqual(metinler(p), ['Plan: 01.11 20:40', '2 gün 22 saat gecikti', 'Sonraki: 08.11 20:40'])
    assert.equal(p[1].ton, 'kirmizi')
})

test('kararda bekleyen, süren ve incelemedeki iş de bitmemiş sayılır', () => {
    for (const durum of ['decision', 'in_progress', 'review']) {
        const p = zamanParcalari({ an: '2026-11-02T06:20:00Z', saatDilimi: 'Europe/Istanbul', durum }, SIMDI)
        assert.deepEqual(metinler(p), ['Plan: 02.11 09:20', '2 gün 9 saat gecikti'], durum)
    }
})

test('biten iş: bitiş anı ve eşiğe göre zamanında ya da geç', () => {
    const an = '2026-10-25T17:40:00Z'
    const zamaninda = zamanParcalari({ an, saatDilimi: 'Europe/Istanbul', durum: 'done',
        bitis: new Date(Date.parse(an) + (GEC_ESIGI_DK - 1) * 60000).toISOString() }, SIMDI)
    assert.deepEqual(metinler(zamaninda), ['Plan: 25.10 20:40', 'Bitti: 25.10 21:39 · zamanında'])
    assert.equal(zamaninda[1].ton, 'yesil')

    const gec = zamanParcalari({ an, saatDilimi: 'Europe/Istanbul', durum: 'done', bitis: '2026-10-26T07:15:00Z' }, SIMDI)
    assert.deepEqual(metinler(gec), ['Plan: 25.10 20:40', 'Bitti: 26.10 10:15 · 13 saat 35 dk geç'])
    assert.equal(gec[1].ton, 'sari')

    const esik = zamanParcalari({ an, saatDilimi: 'Europe/Istanbul', durum: 'done',
        bitis: new Date(Date.parse(an) + GEC_ESIGI_DK * 60000).toISOString() }, SIMDI)
    assert.equal(esik[1].metin, 'Bitti: 25.10 21:40 · 1 saat geç')               // eşik dahil geç
})

test('kapanan iş "Kapandı" yazar; bitiş anı yoksa yalnız durum', () => {
    assert.deepEqual(metinler(zamanParcalari({ an: '2026-10-25T17:40:00Z', saatDilimi: 'Europe/Istanbul', durum: 'closed',
        bitis: '2026-10-27T09:00:00Z' }, SIMDI)), ['Plan: 25.10 20:40', 'Kapandı: 27.10 12:00 · 1 gün 15 saat geç'])
    assert.deepEqual(metinler(zamanParcalari({ an: '2026-10-25T17:40:00Z', saatDilimi: 'Europe/Istanbul', durum: 'done',
        bitis: null }, SIMDI)), ['Plan: 25.10 20:40', 'Bitti'])
})

test('planlanan an henüz gelmediyse gecikme yazılmaz', () => {
    assert.deepEqual(metinler(zamanParcalari({ an: '2026-11-04T15:43:30Z', saatDilimi: 'Europe/Istanbul', durum: 'open' }, SIMDI)),
        ['Plan: 04.11 18:43', 'zamanı geldi'])
    assert.deepEqual(metinler(zamanParcalari({ an: '2026-11-04T16:00:00Z', saatDilimi: 'Europe/Istanbul', durum: 'open' }, SIMDI)),
        ['Plan: 04.11 19:00', 'zamanı geldi'])
})

test('eski sunucu yanıtı ve bozuk alanlar satırı bozmaz', () => {
    assert.deepEqual(zamanliZaman({ id: 1, zamanli: null }, SIMDI), [])
    assert.deepEqual(zamanliZaman({ id: 1 }, SIMDI), [])
    // saat_dilimi ve sonraki yok (eski sunucu): İstanbul varsayılır, sonraki yazılmaz
    assert.deepEqual(metinler(zamanliZaman({ status: 'open', zamanli: { gorev: 'X', an: '2026-11-01T17:40:00Z' } }, SIMDI)),
        ['Plan: 01.11 20:40', '2 gün 22 saat gecikti'])
    assert.deepEqual(metinler(zamanliZaman({ status: 'open', zamanli: { gorev: 'X', an: 'bozuk', sonraki: 'bozuk' } }, SIMDI)), [])
})

test('görev listesi: son runner turunun gecikmesi, hatırlatma ve todosuz tur boş', () => {
    const run = { kind: 'job', scheduled_for: '2026-11-01T17:40:00+00:00', todo: { id: 736, status: 'open', completed_at: null } }
    assert.deepEqual(metinler(turZamani(run, 'Europe/Istanbul', SIMDI)), ['2 gün 22 saat gecikti'])
    assert.deepEqual(metinler(turZamani({ ...run, todo: { status: 'done', completed_at: '2026-11-01T17:50:00Z' } }, 'Europe/Istanbul', SIMDI)),
        ['Bitti: 01.11 20:50 · zamanında'])
    assert.deepEqual(turZamani({ ...run, kind: 'reminder' }, 'Europe/Istanbul', SIMDI), [])
    assert.deepEqual(turZamani({ ...run, todo: null }, 'Europe/Istanbul', SIMDI), [])
    assert.deepEqual(turZamani(null, 'Europe/Istanbul', SIMDI), [])
})
