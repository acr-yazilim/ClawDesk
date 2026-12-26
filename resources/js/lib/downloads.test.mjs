// node --test resources/js/lib/downloads.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { downloadsFrom, versionLabel, platformLine } from './downloads.js'

test('downloadsFrom', () => {
    const list = { mac: { version: '1.3.6' } }
    assert.deepEqual(downloadsFrom({ downloads: list }), list)
    assert.deepEqual(downloadsFrom(null), {})
    assert.deepEqual(downloadsFrom({}), {})
    assert.deepEqual(downloadsFrom({ downloads: [] }), {}, 'dizi platform listesi sayılmaz')
    assert.deepEqual(downloadsFrom({ downloads: 'çöp' }), {})
})

test('versionLabel', () => {
    assert.equal(versionLabel({ version: '1.3.6' }), 'v1.3.6')
    assert.equal(versionLabel({ version: ' v1.4.0 ' }), 'v1.4.0', 'baştaki v ve boşluk tekrarlanmaz')
    assert.equal(versionLabel({ version: '2' }), 'v2')
    assert.equal(versionLabel({ version: '' }), null)
    assert.equal(versionLabel({ version: '1.3.6<script>' }), null, 'sürüm biçimi dışındaki metin gösterilmez')
    assert.equal(versionLabel({ version: 136 }), null, 'sayı değil metin beklenir')
    assert.equal(versionLabel({}), null)
    assert.equal(versionLabel(undefined), null)
})

test('platformLine', () => {
    assert.equal(platformLine('Apple Silicon & Intel', { version: '1.3.6' }), 'Apple Silicon & Intel • v1.3.6')
    assert.equal(platformLine('x86_64', { version: '1.3.6' }), 'x86_64 • v1.3.6')
    assert.equal(platformLine('x86_64', undefined), 'x86_64', 'liste gelmezse sürümsüz, eski numara yok')
})

test('anasayfa sürümü elle yazmaz, listeden okur', () => {
    const vue = readFileSync(new URL('../views/Landing.vue', import.meta.url), 'utf8')
    assert.doesNotMatch(vue, /•\s*v\d/, 'Landing.vue içinde elle yazılmış sürüm kalmamalı')
    assert.match(vue, /axios\.get\('\/api\/downloads'\)/, 'liste /api/downloads ucundan çekilmeli')
    // Satırlar platform listesinden çizilir; alt satır sürümü listeden (downloads[kod]) alır.
    assert.match(vue, /platformLine\(p\.bilgi, downloads\[p\.kod\]\)/)
    assert.match(vue, /kod: 'mac'[^}]*bilgi: t\('landing\.dlMacInfo'\)/)
    assert.match(vue, /kod: 'ubuntu'[^}]*bilgi: t\('landing\.dlLinuxInfo'\)/)
})
