import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { panelBaglari } from './panelMenu.js'

const keys = (l) => l.map((b) => b.key)
const secili = (l) => l.filter((b) => b.secili).map((b) => b.key)

test('only Projects and Notifications are visible when feature flags are off', () => {
    assert.deepEqual(keys(panelBaglari('/admin', {})), ['nav.projects', 'nav.notifications'])
    assert.deepEqual(keys(panelBaglari('/admin', null)), ['nav.projects', 'nav.notifications'])
    assert.deepEqual(keys(panelBaglari('/admin', { schedules: 'true' })), ['nav.projects', 'nav.notifications'])
})

test('enabled flags add Schedules and AI & MCP in fixed order', () => {
    assert.deepEqual(
        keys(panelBaglari('/admin', { schedules: true, ai: true })),
        ['nav.projects', 'nav.schedules', 'nav.ai', 'nav.notifications']
    )
})

test('active item matches route path', () => {
    const f = { schedules: true, ai: true }
    assert.deepEqual(secili(panelBaglari('/admin', f)), ['nav.projects'])
    assert.deepEqual(secili(panelBaglari('/admin/projects/12', f)), ['nav.projects'])
    assert.deepEqual(secili(panelBaglari('/admin/schedules', f)), ['nav.schedules'])
    assert.deepEqual(secili(panelBaglari('/admin/ai', f)), ['nav.ai'])
    assert.deepEqual(secili(panelBaglari('/admin/settings', f)), ['nav.notifications'])
})

test('every menu path exists in app.js routes', () => {
    const routes = readFileSync(new URL('../app.js', import.meta.url), 'utf8')
    for (const b of panelBaglari('/', { schedules: true, ai: true })) {
        assert.ok(routes.includes(`path: '${b.to}'`), `missing route ${b.to}`)
    }
})

test('feature flag names match server features payload', () => {
    const php = readFileSync(new URL('../../../app/Http/Controllers/Api/AdminAuthController.php', import.meta.url), 'utf8')
    assert.match(php, /'schedules'\s*=>/)
    assert.match(php, /'ai'\s*=>/)
    assert.match(php, /'self_hosted'\s*=>/)
})
