import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { SIFRE_EN_AZ, girisHatasi, kayitHatasi, kayitOnDenetim } from './hesapFormu.js'

const reply = (status, data = {}) => ({ response: { status, data } })

test('login error mapping returns localized messages', () => {
    assert.equal(girisHatasi(reply(401, { message: 'bad' }), 'en'), 'Invalid email or password.')
    assert.equal(girisHatasi(reply(401, { message: 'bad' }), 'tr'), 'E-posta ya da şifre yanlış.')
})

test('login handles rate limit, validation, network, and generic errors', () => {
    assert.match(girisHatasi(reply(429), 'en'), /Too many attempts/)
    assert.equal(girisHatasi(reply(422, { errors: { email: ['Email invalid.'] } }), 'en'), 'Email invalid.')
    assert.equal(girisHatasi(reply(422, {}), 'en'), 'Please check your email and password.')
    assert.match(girisHatasi(new Error('Network Error'), 'en'), /Could not reach the server/)
    assert.match(girisHatasi(reply(500), 'en'), /Something went wrong/)
    assert.match(girisHatasi(undefined, 'tr'), /Sunucuya ulaşılamadı/)
})

test('register error mapping handles disabled registration and field errors', () => {
    assert.match(kayitHatasi(reply(403), 'en'), /Registration is disabled/)
    assert.match(kayitHatasi(reply(403), 'tr'), /yeni kayıt kapalı/)
    const m = kayitHatasi(reply(422, { errors: { email: ['Taken.'], password: ['Too short.'] } }), 'en')
    assert.equal(m, 'Taken. Too short.')
    assert.match(kayitHatasi(reply(429), 'en'), /Too many attempts/)
    assert.match(kayitHatasi(new Error('x'), 'en'), /Could not reach the server/)
})

test('register pre-check validates password length and confirmation', () => {
    assert.match(kayitOnDenetim({ sifre: '12345', tekrar: '12345' }, 'en'), /at least 6/)
    assert.equal(kayitOnDenetim({ sifre: 'abcdef', tekrar: 'abcdeg' }, 'en'), 'Passwords do not match.')
    assert.equal(kayitOnDenetim({ sifre: 'abcdef', tekrar: 'abcdef' }, 'en'), null)
    assert.match(kayitOnDenetim({ sifre: '12345', tekrar: '12345' }, 'tr'), /en az 6/)
})

test('password minimum matches server rule', () => {
    const php = readFileSync(new URL('../../../app/Http/Controllers/Api/AdminAuthController.php', import.meta.url), 'utf8')
    assert.match(php, new RegExp(`'password' => \\[[^\\]]*'min:${SIFRE_EN_AZ}'`))
})
