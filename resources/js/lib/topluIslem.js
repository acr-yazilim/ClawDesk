// Görev listesinde çoklu seçim ve toplu işlem (12.12.2026). Saf mantık: AdminProject.vue yalnız bunu kullanır;
// node --test ile sınanır (topluIslem.test.mjs).
//
// Toplu işlem için ayrı sunucu ucu YOK: ekran, var olan tek görev uçlarını (onay, durum, silme) her görev için
// ayrı çağırır. Böylece yetki denetimi ve onay kuralı tek yerde (AdminApiController) kalır; bir görevin hatası
// ötekileri durdurmaz ve hiçbir veritabanı işlemi birden çok görevi kilitlemez.

// Bitmiş iş onay beklemez: done/closed görevlerde ne rozet ne "Onayla" düğmesi gösterilir.
export const BITMIS_DURUMLAR = ['done', 'closed']

// Toplu durum seçiminde sunulan durumlar (karttaki seçim kutusuyla aynı sıra).
export const TOPLU_DURUMLAR = ['open', 'in_progress', 'review', 'done', 'closed', 'decision']

// Aynı anda en çok kaç istek gider. Sunucuyu ve tarayıcıyı boğmaz; 100 görev birkaç saniyede biter.
export const ES_ZAMAN = 4

/** Görev insan onayı bekliyor mu? (Kart rozeti, "Onayla" düğmesi ve toplu onay aynı kuralı kullanır.) */
export function onayBekliyor(todo) {
    return !!todo && !todo.approved && !BITMIS_DURUMLAR.includes(todo.status)
}

/** Seçili kimliklerden yalnız listede görünenleri, listedeki sırayla verir. */
export function gorunenSecili(secili, todos) {
    const kume = secili instanceof Set ? secili : new Set(secili || [])
    return (todos || []).filter(t => kume.has(t.id)).map(t => t.id)
}

/** "Tümünü seç" kutusunun hali: 'hepsi' | 'kismen' | 'hic'. Liste boşsa 'hic'. */
export function tumuDurumu(secili, todos) {
    const n = gorunenSecili(secili, todos).length
    if (n === 0) return 'hic'
    return n === (todos || []).length ? 'hepsi' : 'kismen'
}

/** "Tümünü seç" kutusuna basılınca yeni seçim: hepsi seçiliyse görünenler bırakılır, değilse hepsi seçilir. */
export function tumunuDegistir(secili, todos) {
    const yeni = new Set(secili || [])
    const ids = (todos || []).map(t => t.id)
    if (tumuDurumu(secili, todos) === 'hepsi') ids.forEach(id => yeni.delete(id))
    else ids.forEach(id => yeni.add(id))
    return yeni
}

/**
 * Tek görevin seçimini değiştirir. `oncekiId` verilirse ve iki görev de listedeyse (Shift ile tıklama) aradaki
 * bütün görevler tıklanan görevin yeni haline getirilir.
 */
export function secimiDegistir(secili, todos, id, oncekiId = null) {
    const yeni = new Set(secili || [])
    const secilecek = !yeni.has(id)
    const ids = (todos || []).map(t => t.id)
    const bas = oncekiId == null ? -1 : ids.indexOf(oncekiId)
    const son = ids.indexOf(id)
    const aralik = bas !== -1 && son !== -1
        ? ids.slice(Math.min(bas, son), Math.max(bas, son) + 1)
        : [id]
    aralik.forEach(x => (secilecek ? yeni.add(x) : yeni.delete(x)))
    return yeni
}

/** Listede artık olmayan kimlikleri seçimden çıkarır (süzgeç değişti, görev silindi). */
export function secimiBuda(secili, todos) {
    return new Set(gorunenSecili(secili, todos))
}

/** Seçili görevlerden onay bekleyenlerin kimlikleri. */
export function onayAdaylari(secili, todos) {
    const kume = new Set(gorunenSecili(secili, todos))
    return (todos || []).filter(t => kume.has(t.id) && onayBekliyor(t)).map(t => t.id)
}

/** Seçili görevlerden durumu hedeften farklı olanların kimlikleri (aynı durumdaki görev için istek gitmez). */
export function durumAdaylari(secili, todos, durum) {
    if (!TOPLU_DURUMLAR.includes(durum)) return []
    const kume = new Set(gorunenSecili(secili, todos))
    return (todos || []).filter(t => kume.has(t.id) && t.status !== durum).map(t => t.id)
}

/**
 * Bir isteğin hatasını kullanıcının anlayacağı kısa Türkçe metne çevirir. Sunucunun kendi metni yalnız doğrulama
 * gibi kullanıcıya yönelik hatalarda (4xx) gösterilir; "No query results for model …" gibi iç metinler gösterilmez.
 */
export function hataMesaji(e) {
    const durum = e?.response?.status
    if (durum === 404) return 'görev bulunamadı (silinmiş olabilir)'
    if (durum === 403) return 'bu görev için yetkiniz yok'
    if (durum === 401 || durum === 419) return 'oturumun süresi doldu, sayfayı yenileyin'
    if (durum === 429) return 'çok fazla istek gitti, biraz sonra tekrar deneyin'
    const metin = e?.response?.data?.message
    if (durum >= 400 && durum < 500 && typeof metin === 'string' && metin.trim()) return metin.trim()
    if (durum) return 'sunucu hatası'
    return 'bağlantı hatası'
}

/**
 * `is(id)` işini her kimlik için çalıştırır; aynı anda en çok `esZaman` iş koşar. Hiçbir zaman hata fırlatmaz:
 * başarısız işler `hatali` listesine `hataMesaji` metniyle girer. `ilerleme(biten, toplam)` her işten sonra çağrılır.
 */
export async function topluKos(idler, is, { esZaman = ES_ZAMAN, ilerleme = null } = {}) {
    const liste = [...(idler || [])]
    const basarili = []
    const hatali = []
    let sira = 0
    let biten = 0
    const isci = async () => {
        while (sira < liste.length) {
            const id = liste[sira++]
            try {
                await is(id)
                basarili.push(id)
            } catch (e) {
                hatali.push({ id, mesaj: hataMesaji(e) })
            }
            biten++
            if (ilerleme) ilerleme(biten, liste.length)
        }
    }
    const say = Math.max(1, Math.min(esZaman, liste.length))
    await Promise.all(Array.from({ length: liste.length ? say : 0 }, isci))
    // Sonuç listedeki sırayla döner (eş zamanlı bitiş sırası ekrana yansımaz).
    const sirala = (a, b) => liste.indexOf(a) - liste.indexOf(b)
    basarili.sort(sirala)
    hatali.sort((a, b) => sirala(a.id, b.id))
    return { basarili, hatali }
}

const EYLEM_FIILLERI = { onay: 'onaylandı', durum: 'güncellendi', sil: 'silindi' }

/** Toplu işlemin sonucunu tek satırda anlatır. `atlanan`: işlem gerekmediği için istek gitmeyen görev sayısı. */
export function sonucMetni(eylem, { basarili = [], hatali = [] } = {}, atlanan = 0) {
    const parcalar = []
    if (basarili.length) parcalar.push(`${basarili.length} görev ${EYLEM_FIILLERI[eylem] || 'işlendi'}.`)
    if (atlanan) parcalar.push(`${atlanan} görev zaten uygundu, atlandı.`)
    if (hatali.length) parcalar.push(`${hatali.length} görevde hata: ${hatali[0].mesaj}`)
    if (!parcalar.length) parcalar.push('İşlenecek görev yok.')
    return parcalar.join(' ')
}

/** İşlemden önce sorulan onay sorusu. */
export function onaySorusu(eylem, sayi, durumEtiketi = '') {
    if (eylem === 'onay') return `${sayi} görev onaylanacak. Onaylanan işleri runner alabilir. Devam edilsin mi?`
    if (eylem === 'durum') return `${sayi} görevin durumu "${durumEtiketi}" olacak. Devam edilsin mi?`
    return `${sayi} görev silinecek. Bağlı görseller de silinir ve geri alınamaz. Devam edilsin mi?`
}
