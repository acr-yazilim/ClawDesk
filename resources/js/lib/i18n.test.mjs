import { test } from 'node:test'
import assert from 'node:assert/strict'
import en from './locales/en.js'
import tr from './locales/tr.js'
import { locale, setLocale, toggleLocale, translate } from './i18n.js'

test('default locale is English', () => {
    setLocale('en')
    assert.equal(locale.value, 'en')
    assert.equal(translate('nav.projects'), 'Projects')
})

test('switching and toggling locale updates translations', () => {
    setLocale('en')
    assert.equal(toggleLocale(), 'tr')
    assert.equal(translate('nav.projects'), 'Projeler')
    assert.equal(toggleLocale(), 'en')
    assert.equal(translate('nav.projects'), 'Projects')
})

test('interpolation replaces named placeholders', () => {
    assert.equal(translate('common.pageOf', { page: 2, total: 5 }, 'en'), 'Page 2 / 5')
    assert.equal(translate('common.pageOf', { page: 2, total: 5 }, 'tr'), 'Sayfa 2 / 5')
})

test('en and tr dictionaries have identical key parity', () => {
    const enKeys = Object.keys(en).sort()
    const trKeys = Object.keys(tr).sort()
    assert.deepEqual(trKeys, enKeys)
})

test('tr dictionary has no circumflex characters', () => {
    for (const [k, v] of Object.entries(tr)) {
        assert.doesNotMatch(v, /[âîûÂÎÛ]/, `circumflex found in tr key "${k}": ${v}`)
    }
})
