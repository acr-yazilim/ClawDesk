// node --test resources/js/lib/kararGorsel.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { sahipKarari, gorselSayisi, gorselAdresleri, isGorselAdresleri, portalKoku } from './kararGorsel.js'

test('sahibe yönelen soru tanınır; boş ya da portal hedefi sahip değildir', () => {
    assert.equal(sahipKarari({ decision_target: 'owner' }), true)
    for (const t of [{ decision_target: 'portal' }, {}, null, undefined]) assert.equal(sahipKarari(t), false)
})

test('görsel adresleri sırayla kurulur; panel ve portal kökü', () => {
    const t = { id: 42, decision_version: 3, decision_images: [{ index: 0 }, { index: 1 }] }
    assert.deepEqual(gorselAdresleri('/api/admin', t), ['/api/admin/todos/42/decision-images/3/0', '/api/admin/todos/42/decision-images/3/1'])
    const kok = portalKoku('XYppFx', 'ppk_abc')
    assert.equal(kok, '/api/portal/XYppFx/p/ppk_abc')
    assert.deepEqual(gorselAdresleri(kok, { id: '7', decision_version: 1, decision_images: [{}] }), ['/api/portal/XYppFx/p/ppk_abc/todos/7/decision-images/1/0'])
})

test('bozuk girdide adres üretilmez', () => {
    assert.deepEqual(gorselAdresleri('/api/admin', { id: 42 }), [])
    assert.deepEqual(gorselAdresleri('/api/admin', { id: 42, decision_images: [{}] }), [], 'sürümsüz adres kurulmaz')
    assert.deepEqual(gorselAdresleri('/api/admin', { id: 42, decision_version: 0, decision_images: [{}] }), [])
    assert.deepEqual(gorselAdresleri('/api/admin', { id: 42, decision_images: 'x' }), [])
    assert.deepEqual(gorselAdresleri('/api/admin', { id: '4/2', decision_images: [{}] }), [])
    assert.deepEqual(gorselAdresleri('https://kotu.example', { id: 1, decision_images: [{}] }), [])
    assert.deepEqual(gorselAdresleri(null, { id: 1, decision_images: [{}] }), [])
    assert.equal(gorselSayisi(null), 0)
    assert.equal(portalKoku('a/b', 'x'), null)
    assert.equal(portalKoku('a', '../x'), null)
    assert.equal(portalKoku(undefined, 'x'), null)
})

test('işin kendi görselleri yetkili uçtan istenir; /storage adresi kurulmaz', () => {
    assert.deepEqual(isGorselAdresleri('/api/admin', { id: 9, images: ['todo-images/a.png', 'todo-images/b.jpg'] }),
        ['/api/admin/todos/9/images/0', '/api/admin/todos/9/images/1'])
    const kok = portalKoku('XYppFx', 'ppk_abc')
    assert.deepEqual(isGorselAdresleri(kok, { id: 7, image_count: 1 }), ['/api/portal/XYppFx/p/ppk_abc/todos/7/images/0'])
    for (const t of [{ id: 7 }, { id: 7, images: null }, { id: 7, image_count: 0 }, { id: 7, image_count: -1 }, { id: 7, image_count: 'x' }, { id: '7/1', images: ['a'] }, null]) {
        assert.deepEqual(isGorselAdresleri('/api/admin', t), [])
    }
    assert.deepEqual(isGorselAdresleri(null, { id: 7, images: ['a'] }), [], 'portal kökü bozuksa adres yok')
    assert.deepEqual(isGorselAdresleri('/storage', { id: 7, images: ['a'] }), [])
    assert.equal(isGorselAdresleri('/api/admin', { id: 7, image_count: 9999 }).length, 50)
})
