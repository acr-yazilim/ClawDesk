import { test } from 'node:test'
import assert from 'node:assert/strict'
import { durumEtiketi, durumAdi, kararCevaplandi, KARAR_VERILDI_ETIKETI } from './todoDurum.js'

test('cevapsız karar "Karar Bekliyor" der', () => {
    assert.equal(durumEtiketi({ status: 'decision', decision_answer: null }), 'Karar Bekliyor')
    assert.equal(durumEtiketi({ status: 'decision' }), 'Karar Bekliyor')
    assert.equal(durumEtiketi({ status: 'decision', decision_answer: '   ' }), 'Karar Bekliyor')
})

test('cevaplanmış karar "Karar verildi · sırada" der (iş 760 olayı)', () => {
    assert.equal(durumEtiketi({ status: 'decision', decision_answer: '✅ Tümünü onayla' }), KARAR_VERILDI_ETIKETI)
    assert.equal(kararCevaplandi({ status: 'decision', decision_answer: 'Evet' }), true)
})

test('portal: sahip sorusunun cevap metni gelmez, zaman yeter', () => {
    assert.equal(durumEtiketi({ status: 'decision', decision_answer: null, decision_answered_at: '2026-11-04T22:46:36Z' }), KARAR_VERILDI_ETIKETI)
    assert.equal(kararCevaplandi({ status: 'decision', decision_answer: null, decision_answered_at: null }), false)
})

test('runner işi alınca eski cevap etiketi değiştirmez', () => {
    assert.equal(durumEtiketi({ status: 'in_progress', decision_answer: 'Evet' }), 'Devam Ediyor')
    assert.equal(durumEtiketi({ status: 'done', decision_answer: 'Evet' }), 'Tamamlandı')
    assert.equal(kararCevaplandi({ status: 'in_progress', decision_answer: 'Evet' }), false)
})

test('bilinmeyen durum ve bozuk girdi', () => {
    assert.equal(durumEtiketi({ status: 'tuhaf' }), 'tuhaf')
    assert.equal(durumEtiketi(null), undefined)
    assert.equal(kararCevaplandi(undefined), false)
    assert.equal(kararCevaplandi({ status: 'decision', decision_answer: 5 }), false)
    assert.equal(durumAdi('open'), 'Açık')
})
