// node --test resources/js/lib/isAlimi.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { isAlimiEtiketi, durdurmaSorusu, RUNNER_NOTU } from './isAlimi.js'

test('açık anahtar ne yaptığını söyler', () => {
    const e = isAlimiEtiketi(true)
    assert.equal(e.button, 'İş alımı: Açık')
    assert.equal(e.tone, 'green')
    assert.match(e.help, /yeni iş alıyor/)
    assert.match(e.help, /süren iş bitene kadar sürer/)
    assert.match(e.title, /durdurmak için tıkla/)
})

test('kapalı anahtar durduğunu ve işlerin beklediğini söyler', () => {
    for (const v of [false, 0, '0']) {
        const e = isAlimiEtiketi(v)
        assert.equal(e.button, 'İş alımı: Durduruldu', `değer ${JSON.stringify(v)}`)
        assert.equal(e.tone, 'amber')
        assert.match(e.help, /yeni iş vermiyor/)
        assert.match(e.title, /yeniden açmak için tıkla/)
    }
})

test('alan gelmezse açık sayılır (sunucu varsayılanı açık)', () => {
    assert.equal(isAlimiEtiketi(undefined).button, 'İş alımı: Açık')
    assert.equal(isAlimiEtiketi(null).tone, 'green')
    assert.equal(isAlimiEtiketi(1).tone, 'green')
})

test('eski "Aktif/Pasif" ve "Agent" sözleri kalmadı', () => {
    for (const e of [isAlimiEtiketi(true), isAlimiEtiketi(false)]) {
        for (const s of [e.button, e.title, e.help]) {
            assert.doesNotMatch(s, /Aktif|Pasif|Agent/)
        }
    }
})

test('durdururken sorar, açarken sormaz', () => {
    assert.equal(durdurmaSorusu(true, 'rotasinav-kanal'),
        '"rotasinav-kanal" projesinde iş alımı durdurulsun mu? Runner yeni iş almaz; süren iş bitene kadar sürer.')
    assert.match(durdurmaSorusu(true), /^iş alımı durdurulsun mu\?/)
    assert.equal(durdurmaSorusu(false, 'x'), null)
    assert.equal(durdurmaSorusu(0), null)
})

test('runner notu bilgisayar ayarını anlatır', () => {
    assert.match(RUNNER_NOTU, /Config Manager/)
})

test('kısa etiket listede kullanılır ve emoji taşımaz', () => {
    assert.equal(isAlimiEtiketi(true).kisa, 'Açık')
    assert.equal(isAlimiEtiketi(false).kisa, 'Durdu')
    for (const e of [isAlimiEtiketi(true), isAlimiEtiketi(false)]) {
        for (const s of [e.button, e.kisa]) assert.doesNotMatch(s, /\p{Extended_Pictographic}/u, s)
    }
})
