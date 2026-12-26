// İş süresi için saf yardımcılar (DOM/Vue bağımsız — node --test ile test edilir). docs/IS-SURESI.md.
// Sunucu süreyi saniye verir (`work_seconds`, `work.seconds`); ay İstanbul saatine göredir (`work.period`, YYYY-MM).
// Portal ve panel aynı metni buradan okur.

const AYLAR = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık']

/** Süre ne demek: müşteriye ve sahibe aynı açıklama. */
export const SURE_NOTU = 'Claw çalışma süresi, ajanın işi yürüttüğü süredir. Kuyrukta ve karar beklerken geçen süre ile hatayla yarıda kalan çalışma sayılmaz.'

/** Saniyeyi "1 sa 25 dk" biçimine çevirir. Sayı değilse ya da 0 ise boş metin (ekranda gösterilmez). */
export function sureMetni(seconds) {
    const s = Number(seconds)
    if (!Number.isFinite(s) || s <= 0) return ''
    if (s < 60) return '1 dk altı'
    const dakika = Math.floor(s / 60)
    const saat = Math.floor(dakika / 60)
    const kalan = dakika % 60
    if (saat === 0) return `${dakika} dk`
    return kalan === 0 ? `${saat} sa` : `${saat} sa ${kalan} dk`
}

/** "2026-10" → "Ekim 2026". Bozuk değerde boş metin. */
export function ayAdi(period) {
    const m = /^(\d{4})-(0[1-9]|1[0-2])$/.exec(String(period ?? ''))
    return m ? `${AYLAR[Number(m[2]) - 1]} ${m[1]}` : ''
}

/** İş kartındaki satır; süre yoksa boş metin. */
export function isSuresiEtiketi(seconds) {
    const metin = sureMetni(seconds)
    return metin ? `⏱ Claw çalışma süresi: ${metin}` : ''
}

const SURE_ALANLARI = ['work_seconds', 'billable_seconds', 'estimate', 'pending_overrun']

/**
 * Panelde iş güncellenince (durum, onay) sunucu yanıtı süre ve tahmin alanlarını taşımaz; kartta kaybolmasınlar.
 * Yanıtın taşıdığı alana dokunulmaz; eski nesnede olmayan alan eklenmez.
 */
export function sureKoru(eski, yeni) {
    if (!yeni || !eski) return yeni
    const eksik = SURE_ALANLARI.filter(a => yeni[a] === undefined && eski[a] !== undefined)
    if (eksik.length === 0) return yeni
    return { ...yeni, ...Object.fromEntries(eksik.map(a => [a, eski[a]])) }
}

const TAHMIN_DURUMU = { proposed: 'onay bekliyor', accepted: 'kabul edildi', declined: 'kabul edilmedi' }

/**
 * Süre tahmini satırı (paket portalı; docs/IS-SURESI.md bölüm 6). Tavan: bu süreye kadar pakete kendiliğinden yazılır.
 * Tahmin yoksa boş metin.
 */
export function tahminEtiketi(estimate) {
    if (!estimate || !sureMetni(estimate.seconds)) return ''
    const tavan = sureMetni(estimate.cap_seconds)
    const durum = TAHMIN_DURUMU[estimate.status] ? ` · ${TAHMIN_DURUMU[estimate.status]}` : ''
    return `📏 Tahmin: ${sureMetni(estimate.seconds)}${tavan ? ` (en çok ${tavan})` : ''}${durum}`
}

/** Sahibin kararını bekleyen aşım (panel). Yoksa boş metin. */
export function asimEtiketi(pending) {
    const s = sureMetni(pending?.seconds)
    return s ? `⏱ Onay bekleyen aşım: ${s}` : ''
}

/** Ay toplamı kutusu: { baslik, deger }. Sunucu alanı gelmediyse null (eski yanıt): kutu gösterilmez. */
export function ayToplami(work) {
    if (!work || typeof work !== 'object' || !ayAdi(work.period)) return null
    return {
        baslik: `Bu ay (${ayAdi(work.period)}) Claw çalışma süresi`,
        deger: sureMetni(work.seconds) || 'Henüz yok',
    }
}
