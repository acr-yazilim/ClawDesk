// Karar sorusunun hedefi ve görselleri (docs/IS-SURESI.md bölüm 5 "Hedef ve görsel"; 04.11.2026).
// Saf mantık: ekranlar (AdminProject, PortalView) yalnız bunu kullanır; node --test ile sınanır.

const SAYI = /^[1-9][0-9]{0,11}$/

/** Soruyu proje sahibi mi cevaplar? (portal bu soruyu cevaplayamaz) */
export function sahipKarari(todo) {
    return todo?.decision_target === 'owner'
}

/** Görsel sayısı (panelde tam liste, portalda özet gelir; ikisi de dizidir). */
export function gorselSayisi(todo) {
    const list = todo?.decision_images
    return Array.isArray(list) ? list.length : 0
}

/**
 * Görsel adresleri. `kok`: panelde '/api/admin', portalda '/api/portal/<istemci>/p/<belirteç>'.
 * Adres sayısal iş kimliği, sorunun SÜRÜMÜ ve sıra ile kurulur: yeni soru açılınca eski adres geçersiz olur ve tarayıcı
 * eski görseli yeni sorunun yanında göstermez. Bozuk girdide boş liste.
 */
export function gorselAdresleri(kok, todo) {
    const id = String(todo?.id ?? '')
    const surum = String(todo?.decision_version ?? '')
    if (typeof kok !== 'string' || !kok.startsWith('/api/') || !SAYI.test(id) || !SAYI.test(surum)) return []
    const n = gorselSayisi(todo)
    return Array.from({ length: n }, (_, i) => `${kok}/todos/${id}/decision-images/${surum}/${i}`)
}

/**
 * İşin kendi görselleri (talebe eklenen ekran görüntüleri, fotoğraflar). Adres iş kimliği ve sırayla kurulur ve görseli
 * yetkili uç verir (panel oturumu ya da portal anahtarı; App\Services\TodoImages). Panelde `images` dizisi, portalda
 * `image_count` gelir. "/storage/<yol>" adresi imzasız açılmaz; ekranlar onu kullanmaz. Bozuk girdide boş liste.
 */
export function isGorselAdresleri(kok, todo) {
    const id = String(todo?.id ?? '')
    if (typeof kok !== 'string' || !kok.startsWith('/api/') || !SAYI.test(id)) return []
    const n = Array.isArray(todo?.images) ? todo.images.length : Number.isInteger(todo?.image_count) && todo.image_count > 0 ? Math.min(todo.image_count, 50) : 0
    return Array.from({ length: n }, (_, i) => `${kok}/todos/${id}/images/${i}`)
}

/** Portal kökü: istemci kodu ve belirteç yalnız güvenli karakterlerden oluşur, aksi halde null. */
export function portalKoku(istemci, belirtec) {
    const ok = (v) => typeof v === 'string' && /^[A-Za-z0-9_-]{1,128}$/.test(v)
    return ok(istemci) && ok(belirtec) ? `/api/portal/${istemci}/p/${belirtec}` : null
}
