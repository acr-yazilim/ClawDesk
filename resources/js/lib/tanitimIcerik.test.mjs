import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { getLandingContent, PARCALAR, AJANLAR, KULLANIMLAR, KONTROLLER, SSS } from './tanitimIcerik.js'
import { ADIMLAR, getFlowSteps } from './tanitimAkisi.js'

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8')

test('agent order and slugs match server ProjectSeeder', () => {
    const seeder = read('../../../database/seeders/ProjectSeeder.php')
    const server = [...seeder.matchAll(/'slug' => '(\w+)'/g)].map((m) => m[1])
    assert.deepEqual(AJANLAR.map((a) => a.kimlik), server)
    assert.deepEqual(getLandingContent('tr').AJANLAR.map((a) => a.kimlik), server)
})

test('animated flow uses the same agent names in EN and TR', () => {
    assert.deepEqual(ADIMLAR.map((a) => a.ajan), AJANLAR.map((a) => a.ad))
    assert.deepEqual(getFlowSteps('tr').map((a) => a.ajan), getLandingContent('tr').AJANLAR.map((a) => a.ad))
})

test('every block has concise non-empty copy in EN and TR', () => {
    for (const code of ['en', 'tr']) {
        const c = getLandingContent(code)
        for (const [name, list, fields] of [
            ['PARCALAR', c.PARCALAR, ['ad', 'baslik', 'metin']],
            ['AJANLAR', c.AJANLAR, ['ad', 'metin']],
            ['KULLANIMLAR', c.KULLANIMLAR, ['baslik', 'metin']],
            ['KONTROLLER', c.KONTROLLER, ['baslik', 'metin']],
            ['SSS', c.SSS, ['soru', 'cevap']],
        ]) {
            assert.ok(list.length > 0, `${code}.${name}`)
            for (const o of list) {
                for (const f of fields) assert.ok(typeof o[f] === 'string' && o[f].trim(), `${code}.${name}.${f}`)
                const text = o.metin ?? o.cevap
                if (code === 'tr') assert.doesNotMatch(text, /[âîûÂÎÛ]/, `circumflex in ${name}: ${text}`)
            }
        }
    }
    assert.ok(PARCALAR.length === 3 && KULLANIMLAR.length === 3 && KONTROLLER.length === 4 && SSS.length >= 4)
})

test('referenced features exist in codebase', () => {
    const project = read('../views/AdminProject.vue')
    for (const mode of ['auto', 'ai', 'human']) assert.ok(project.includes(`<option value="${mode}">`), `approval mode ${mode}`)
    assert.ok(read('../../../scripts/claude-guard.py').includes('ACR_CLAW_RUNNER'), 'guard runner mode')
    assert.ok(read('../../../app/Services/WorkTime.php').length > 0, 'work time service')
    assert.ok(read('../../../app/Services/Decisions/DecisionTelegram.php').length > 0, 'Telegram decision buttons')
    assert.ok(/project_dir/.test(read('../../../scripts/config-manager.py')), 'project dir config')
})
