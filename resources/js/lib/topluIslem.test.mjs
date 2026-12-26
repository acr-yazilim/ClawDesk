import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
    onayBekliyor, gorunenSecili, tumuDurumu, tumunuDegistir, secimiDegistir, secimiBuda,
    onayAdaylari, durumAdaylari, topluKos, sonucMetni, onaySorusu, hataMesaji, TOPLU_DURUMLAR,
} from './topluIslem.js'

const liste = [
    { id: 10, status: 'decision', approved: false },
    { id: 11, status: 'open', approved: true },
    { id: 12, status: 'done', approved: false },
    { id: 13, status: 'open', approved: false },
    { id: 14, status: 'closed', approved: true },
]

test('onayBekliyor: onaysız ve bitmemiş görev onay bekler; bitmiş görev beklemez', () => {
    assert.equal(onayBekliyor(liste[0]), true)
    assert.equal(onayBekliyor(liste[1]), false)
    assert.equal(onayBekliyor(liste[2]), false) // done: onaysız ama bitmiş
    assert.equal(onayBekliyor(null), false)
})

test('gorunenSecili: listede olmayan kimlik sayılmaz, sıra listedeki sıradır', () => {
    assert.deepEqual(gorunenSecili(new Set([13, 99, 10]), liste), [10, 13])
    assert.deepEqual(gorunenSecili([11], liste), [11])
    assert.deepEqual(gorunenSecili(null, liste), [])
})

test('tumuDurumu: hiç, kısmen, hepsi; boş liste hiç', () => {
    assert.equal(tumuDurumu(new Set(), liste), 'hic')
    assert.equal(tumuDurumu(new Set([10]), liste), 'kismen')
    assert.equal(tumuDurumu(new Set(liste.map(t => t.id)), liste), 'hepsi')
    assert.equal(tumuDurumu(new Set([10]), []), 'hic')
    assert.equal(tumuDurumu(new Set([99]), liste), 'hic') // görünmeyen seçim sayılmaz
})

test('tumunuDegistir: kısmi seçimde hepsini seçer, tam seçimde görünenleri bırakır', () => {
    assert.deepEqual([...tumunuDegistir(new Set([10]), liste)].sort(), [10, 11, 12, 13, 14])
    const bos = tumunuDegistir(new Set([10, 11, 12, 13, 14]), liste)
    assert.equal(bos.size, 0)
    // Girdi kümesi değişmez (Vue tepkisi yeni küme ile tetiklenir).
    const girdi = new Set([10])
    tumunuDegistir(girdi, liste)
    assert.deepEqual([...girdi], [10])
})

test('secimiDegistir: tek tıklama aç/kapa', () => {
    assert.deepEqual([...secimiDegistir(new Set(), liste, 11)], [11])
    assert.deepEqual([...secimiDegistir(new Set([11]), liste, 11)], [])
})

test('secimiDegistir: Shift ile aralık seçer ve aralığı bırakır (iki yön)', () => {
    assert.deepEqual([...secimiDegistir(new Set([10]), liste, 13, 10)].sort(), [10, 11, 12, 13])
    assert.deepEqual([...secimiDegistir(new Set([13]), liste, 10, 13)].sort(), [10, 11, 12, 13])
    // Tıklanan seçiliyse aralık bırakılır.
    assert.deepEqual([...secimiDegistir(new Set([10, 11, 12, 13]), liste, 12, 10)].sort(), [13])
    // Önceki görev listede yoksa yalnız tıklanan değişir.
    assert.deepEqual([...secimiDegistir(new Set(), liste, 12, 99)], [12])
})

test('secimiBuda: listede kalmayan görev seçimden çıkar', () => {
    assert.deepEqual([...secimiBuda(new Set([10, 99, 14]), liste)], [10, 14])
})

test('onayAdaylari: yalnız seçili ve onay bekleyen görevler', () => {
    assert.deepEqual(onayAdaylari(new Set([10, 11, 12, 13, 99]), liste), [10, 13])
    assert.deepEqual(onayAdaylari(new Set([11, 14]), liste), [])
})

test('durumAdaylari: hedefle aynı durumdaki görev atlanır; geçersiz durum hiçbir şey seçmez', () => {
    assert.deepEqual(durumAdaylari(new Set([10, 11, 13]), liste, 'open'), [10])
    assert.deepEqual(durumAdaylari(new Set([10, 11]), liste, 'closed'), [10, 11])
    assert.deepEqual(durumAdaylari(new Set([10, 11]), liste, 'silindi'), [])
    assert.deepEqual(durumAdaylari(new Set([10]), liste, ''), [])
    assert.ok(TOPLU_DURUMLAR.includes('decision'))
})

test('topluKos: hatalı iş ötekileri durdurmaz, sunucu mesajı alınır, sonuç liste sırasında', async () => {
    const ids = [1, 2, 3, 4, 5, 6]
    const ilerlemeler = []
    const sonuc = await topluKos(ids, async (id) => {
        await new Promise(r => setTimeout(r, (7 - id) * 2)) // ters sırayla biter
        if (id === 3) throw { response: { status: 422, data: { message: 'Durum geçersiz.' } } }
        if (id === 5) throw new Error('Network Error')
    }, { esZaman: 3, ilerleme: (b, t) => ilerlemeler.push([b, t]) })
    assert.deepEqual(sonuc.basarili, [1, 2, 4, 6])
    assert.deepEqual(sonuc.hatali, [{ id: 3, mesaj: 'Durum geçersiz.' }, { id: 5, mesaj: 'bağlantı hatası' }])
    assert.equal(ilerlemeler.length, 6)
    assert.deepEqual(ilerlemeler.at(-1), [6, 6])
})

test('hataMesaji: iç sunucu metni gösterilmez, duruma göre Türkçe metin verilir', () => {
    const hata = (status, message) => ({ response: { status, data: { message } } })
    assert.equal(hataMesaji(hata(404, 'No query results for model [App\\Models\\Todo] 6')), 'görev bulunamadı (silinmiş olabilir)')
    assert.equal(hataMesaji(hata(403, 'This action is unauthorized.')), 'bu görev için yetkiniz yok')
    assert.equal(hataMesaji(hata(419, 'CSRF token mismatch.')), 'oturumun süresi doldu, sayfayı yenileyin')
    assert.equal(hataMesaji(hata(401, 'Unauthenticated.')), 'oturumun süresi doldu, sayfayı yenileyin')
    assert.equal(hataMesaji(hata(429, 'Too Many Attempts.')), 'çok fazla istek gitti, biraz sonra tekrar deneyin')
    assert.equal(hataMesaji(hata(422, '  Not çok uzun.  ')), 'Not çok uzun.')
    assert.equal(hataMesaji(hata(422, '')), 'sunucu hatası')
    assert.equal(hataMesaji(hata(500, 'SQLSTATE[HY000] gizli ayrıntı')), 'sunucu hatası')
    assert.equal(hataMesaji(new Error('Network Error')), 'bağlantı hatası')
    assert.equal(hataMesaji(undefined), 'bağlantı hatası')
})

test('topluKos: aynı anda en çok esZaman iş koşar', async () => {
    let anlik = 0
    let tepe = 0
    await topluKos([1, 2, 3, 4, 5, 6, 7, 8, 9], async () => {
        anlik++
        tepe = Math.max(tepe, anlik)
        await new Promise(r => setTimeout(r, 3))
        anlik--
    }, { esZaman: 4 })
    assert.equal(tepe, 4)
})

test('topluKos: boş listede iş çağrılmaz', async () => {
    let cagri = 0
    const sonuc = await topluKos([], async () => { cagri++ })
    assert.equal(cagri, 0)
    assert.deepEqual(sonuc, { basarili: [], hatali: [] })
})

test('sonucMetni: başarı, atlanan ve hata birlikte anlatılır', () => {
    assert.equal(sonucMetni('onay', { basarili: [1, 2], hatali: [] }), '2 görev onaylandı.')
    assert.equal(sonucMetni('durum', { basarili: [1], hatali: [] }, 2), '1 görev güncellendi. 2 görev zaten uygundu, atlandı.')
    assert.equal(sonucMetni('sil', { basarili: [], hatali: [{ id: 1, mesaj: 'Bulunamadı' }] }), '1 görevde hata: Bulunamadı')
    assert.equal(sonucMetni('onay', { basarili: [], hatali: [] }), 'İşlenecek görev yok.')
})

test('onaySorusu: eyleme göre soru; silme geri alınamaz der', () => {
    assert.match(onaySorusu('onay', 3), /^3 görev onaylanacak/)
    assert.match(onaySorusu('durum', 2, 'Kapatıldı'), /"Kapatıldı"/)
    assert.match(onaySorusu('sil', 5), /geri alınamaz/)
})
