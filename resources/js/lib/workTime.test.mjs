// node --test resources/js/lib/workTime.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { sureMetni, ayAdi, isSuresiEtiketi, ayToplami, sureKoru, tahminEtiketi, asimEtiketi, SURE_NOTU } from './workTime.js'

test('saniye saat ve dakikaya çevrilir, dakika aşağı yuvarlanır', () => {
    assert.equal(sureMetni(59), '1 dk altı')
    assert.equal(sureMetni(60), '1 dk')
    assert.equal(sureMetni(25 * 60 + 59), '25 dk')
    assert.equal(sureMetni(3600), '1 sa')
    assert.equal(sureMetni(85 * 60), '1 sa 25 dk')
    assert.equal(sureMetni(20 * 3600 + 5 * 60), '20 sa 5 dk')
    assert.equal(sureMetni('3600'), '1 sa', 'sayı metin olarak gelse de çalışır')
})

test('süre yoksa ya da bozuksa boş metin döner', () => {
    for (const v of [0, -5, null, undefined, NaN, 'abc', {}]) {
        assert.equal(sureMetni(v), '', `değer ${JSON.stringify(v)}`)
        assert.equal(isSuresiEtiketi(v), '')
    }
})

test('iş kartı etiketi', () => {
    assert.equal(isSuresiEtiketi(85 * 60), '⏱ Claw çalışma süresi: 1 sa 25 dk')
})

test('ay adı Türkçe ve İstanbul ayı biçiminde', () => {
    assert.equal(ayAdi('2026-10'), 'Ekim 2026')
    assert.equal(ayAdi('2027-01'), 'Ocak 2027')
    assert.equal(ayAdi('2026-12'), 'Aralık 2026')
    for (const v of ['2026-13', '2026-1', '', null, undefined]) assert.equal(ayAdi(v), '')
})

test('ay toplamı kutusu', () => {
    assert.deepEqual(ayToplami({ period: '2026-10', seconds: 6 * 3600 + 600 }), {
        baslik: 'Bu ay (Ekim 2026) Claw çalışma süresi',
        deger: '6 sa 10 dk',
    })
    assert.equal(ayToplami({ period: '2026-10', seconds: 0 }).deger, 'Henüz yok')
    assert.equal(ayToplami(null), null, 'eski yanıtta kutu yok')
    assert.equal(ayToplami({ seconds: 10 }), null)
})

test('iş güncellenince kartın süresi korunur', () => {
    const eski = { id: 7, status: 'open', work_seconds: 600 }
    assert.deepEqual(sureKoru(eski, { id: 7, status: 'done' }), { id: 7, status: 'done', work_seconds: 600 })
    const yanitAlanli = { id: 7, status: 'done', work_seconds: 900 }
    assert.equal(sureKoru(eski, yanitAlanli), yanitAlanli)
    const yanit = { id: 9 }
    assert.equal(sureKoru({ id: 9 }, yanit), yanit)
    assert.equal(sureKoru(undefined, yanit), yanit)
    assert.equal(sureKoru(eski, undefined), undefined)
    const tam = { id: 8, work_seconds: 900, billable_seconds: 600, estimate: { seconds: 600 }, pending_overrun: { estimate_id: 1, seconds: 300 } }
    assert.deepEqual(sureKoru(tam, { id: 8, status: 'done' }), { ...tam, status: 'done' })
    assert.deepEqual(sureKoru(tam, { id: 8, estimate: null }).estimate, null, 'yanıt alanı taşıyorsa (null dahil) ona dokunulmaz')
})

test('tahmin satırı süreyi, tavanı ve durumu gösterir', () => {
    assert.equal(tahminEtiketi({ seconds: 7200, cap_seconds: 10800, status: 'proposed' }), '📏 Tahmin: 2 sa (en çok 3 sa) · onay bekliyor')
    assert.equal(tahminEtiketi({ seconds: 1200, cap_seconds: 1800, status: 'accepted' }), '📏 Tahmin: 20 dk (en çok 30 dk) · kabul edildi')
    assert.equal(tahminEtiketi({ seconds: 1200, status: 'declined' }), '📏 Tahmin: 20 dk · kabul edilmedi')
    assert.equal(tahminEtiketi({ seconds: 1200, cap_seconds: 1800, status: 'bilinmeyen' }), '📏 Tahmin: 20 dk (en çok 30 dk)')
    for (const v of [null, undefined, {}, { seconds: 0 }]) assert.equal(tahminEtiketi(v), '')
})

test('aşım satırı yalnız bekleyen aşım varken görünür', () => {
    assert.equal(asimEtiketi({ estimate_id: 3, seconds: 600 }), '⏱ Onay bekleyen aşım: 10 dk')
    for (const v of [null, undefined, { seconds: 0 }]) assert.equal(asimEtiketi(v), '')
})

test('açıklama neyin sayılmadığını söyler', () => {
    assert.match(SURE_NOTU, /kuyrukta/i)
    assert.match(SURE_NOTU, /karar beklerken/)
    assert.match(SURE_NOTU, /hatayla/)
})
