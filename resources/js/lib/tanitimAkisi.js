// Pure animation state logic for the landing page 6-stage pipeline card (tested with node --test).

export const ADIMLAR = Object.freeze([
    Object.freeze({ ad: 'Plan', ajan: 'Planner', sonuc: 'Split into 4 steps' }),
    Object.freeze({ ad: 'Review', ajan: 'Reviewer', sonuc: 'No gaps found' }),
    Object.freeze({ ad: 'Approve', ajan: 'Approver', sonuc: 'Plan approved' }),
    Object.freeze({ ad: 'Code', ajan: 'Developer', sonuc: '3 files · tests pass' }),
    Object.freeze({ ad: 'Deploy', ajan: 'Deployer', sonuc: 'Shipped cleanly' }),
    Object.freeze({ ad: 'Test', ajan: 'Tester', sonuc: 'Verified live' }),
])

const ADIMLAR_TR = Object.freeze([
    Object.freeze({ ad: 'Plan', ajan: 'Planlayıcı', sonuc: '4 adıma bölündü' }),
    Object.freeze({ ad: 'İnceleme', ajan: 'İnceleyici', sonuc: 'Eksik yok' }),
    Object.freeze({ ad: 'Onay', ajan: 'Onaylayıcı', sonuc: 'Plan onaylandı' }),
    Object.freeze({ ad: 'Kod', ajan: 'Geliştirici', sonuc: '3 dosya · test geçti' }),
    Object.freeze({ ad: 'Yayın', ajan: 'Yayıncı', sonuc: 'Canlıya alındı' }),
    Object.freeze({ ad: 'Test', ajan: 'Testçi', sonuc: 'Canlıda denendi' }),
])

export function getFlowSteps(code = 'en') {
    return code === 'tr' ? ADIMLAR_TR : ADIMLAR
}

export const VARSAYILAN_SURE = Object.freeze({ adim: 1600, bekleme: 2800 })

export function turSuresi(adimSayisi = ADIMLAR.length, sure = VARSAYILAN_SURE) {
    return adimSayisi * sure.adim + sure.bekleme
}

export function akisDurumu(gecenMs, adimSayisi = ADIMLAR.length, sure = VARSAYILAN_SURE) {
    const toplam = turSuresi(adimSayisi, sure)
    const ms = Number.isFinite(gecenMs) && gecenMs > 0 ? gecenMs % toplam : 0
    const adimlarSuresi = adimSayisi * sure.adim
    if (ms >= adimlarSuresi) {
        return { aktif: -1, biten: adimSayisi, ilerleme: 1, bitti: true }
    }
    const aktif = Math.floor(ms / sure.adim)
    return { aktif, biten: aktif, ilerleme: (ms % sure.adim) / sure.adim, bitti: false }
}

export function sabitDurum(adimSayisi = ADIMLAR.length) {
    return { aktif: -1, biten: adimSayisi, ilerleme: 1, bitti: true }
}

export function adimHali(sira, durum) {
    if (sira < durum.biten) return 'bitti'
    if (sira === durum.aktif) return 'calisiyor'
    return 'sirada'
}
