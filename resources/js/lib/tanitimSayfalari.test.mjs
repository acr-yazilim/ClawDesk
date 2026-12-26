import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8')
const app = read('../App.vue')
const routes = read('../app.js')

function marketingPaths() {
    const m = app.match(/const TANITIM_YOLLARI = \[([^\]]*)\]/)
    assert.ok(m, 'TANITIM_YOLLARI must exist in App.vue')
    return [...m[1].matchAll(/'([^']+)'/g)].map((x) => x[1])
}

function componentFor(path) {
    const r = routes.match(new RegExp(`path: '${path.replace('/', '\\/')}', component: (\\w+)`))
    assert.ok(r, `route ${path} must exist in app.js`)
    const imp = routes.match(new RegExp(`import ${r[1]} from '\\./views/([\\w/]+\\.vue)'`))
    assert.ok(imp, `import for ${r[1]} must exist`)
    return imp[1]
}

test('marketing paths are landing, login, and register', () => {
    assert.deepEqual(marketingPaths(), ['/', '/login', '/register'])
})

test('each marketing path uses TanitimSayfa', () => {
    for (const path of marketingPaths()) {
        const vue = read(`../views/${componentFor(path)}`)
        assert.match(vue, /<TanitimSayfa>/)
    }
})

test('every view using TanitimSayfa is listed in TANITIM_YOLLARI', () => {
    const listed = new Set(marketingPaths().map(componentFor))
    for (const file of readdirSync(new URL('../views/', import.meta.url))) {
        if (!file.endsWith('.vue')) continue
        if (/<TanitimSayfa>/.test(read(`../views/${file}`))) {
            assert.ok(listed.has(file), `${file} uses TanitimSayfa but is missing from TANITIM_YOLLARI`)
        }
    }
})

test('shared marketing layout includes language switcher and license link', () => {
    const layout = read('../components/tanitim/TanitimSayfa.vue')
    assert.ok(layout.includes('toggleLocale'))
    assert.ok(layout.includes('#license'))
})
