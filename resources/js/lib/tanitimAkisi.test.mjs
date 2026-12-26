import { test } from 'node:test'
import assert from 'node:assert/strict'
import { ADIMLAR, VARSAYILAN_SURE, turSuresi, akisDurumu, sabitDurum, adimHali } from './tanitimAkisi.js'

const S = { adim: 1000, bekleme: 2000 }

test('six steps match agent chain order', () => {
    assert.deepEqual(ADIMLAR.map((a) => a.ad), ['Plan', 'Review', 'Approve', 'Code', 'Deploy', 'Test'])
    for (const a of ADIMLAR) {
        assert.ok(a.ajan && a.sonuc, `${a.ad} has agent and result`)
    }
})

test('tur süresi = adımlar + bekleme', () => {
    assert.equal(turSuresi(6, S), 8000)
    assert.equal(turSuresi(), ADIMLAR.length * VARSAYILAN_SURE.adim + VARSAYILAN_SURE.bekleme)
})

test('başlangıçta ilk adım çalışır, hiçbiri bitmemiştir', () => {
    assert.deepEqual(akisDurumu(0, 6, S), { aktif: 0, biten: 0, ilerleme: 0, bitti: false })
})

test('adım ortasında ilerleme yarıdır', () => {
    const d = akisDurumu(2500, 6, S)
    assert.equal(d.aktif, 2)
    assert.equal(d.biten, 2)
    assert.equal(d.ilerleme, 0.5)
})

test('son adımın son anı hâlâ çalışıyor sayılır', () => {
    const d = akisDurumu(5999, 6, S)
    assert.equal(d.aktif, 5)
    assert.equal(d.bitti, false)
})

test('adımlar bitince bekleme: hepsi bitti, etkin adım yok', () => {
    assert.deepEqual(akisDurumu(6000, 6, S), { aktif: -1, biten: 6, ilerleme: 1, bitti: true })
    assert.equal(akisDurumu(7999, 6, S).bitti, true)
})

test('tur bitince akış baştan başlar', () => {
    assert.deepEqual(akisDurumu(8000, 6, S), akisDurumu(0, 6, S))
    assert.deepEqual(akisDurumu(8000 * 3 + 1500, 6, S), akisDurumu(1500, 6, S))
})

test('geçersiz ya da eksi süre başlangıç sayılır', () => {
    for (const v of [-5, NaN, Infinity, undefined, null, '100']) {
        assert.deepEqual(akisDurumu(v, 6, S), akisDurumu(0, 6, S), String(v))
    }
})

test('sabit durumda (hareket istemeyen kullanıcı) her adım bitmiştir', () => {
    const d = sabitDurum(6)
    assert.equal(d.bitti, true)
    assert.deepEqual([0, 1, 2, 3, 4, 5].map((i) => adimHali(i, d)), Array(6).fill('bitti'))
})

test('adım hâli: önceki bitti, etkin çalışıyor, sonraki sırada', () => {
    const d = akisDurumu(3200, 6, S) // etkin adım 3
    assert.deepEqual([0, 1, 2, 3, 4, 5].map((i) => adimHali(i, d)), [
        'bitti', 'bitti', 'bitti', 'calisiyor', 'sirada', 'sirada',
    ])
})
