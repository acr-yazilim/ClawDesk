// İş alımı anahtarı için saf yardımcılar (DOM/Vue bağımsız — node --test ile test edilir).
// Sunucu alanı `orchestrator_enabled`: açıkken runner bu projeden yeni iş alır, kapalıyken sunucu
// yeni iş vermez (docs/IS-KIRASI.md § 3.7). Panel ve proje listesi aynı metni buradan okur.

const ACIK = {
    button: 'İş alımı: Açık',
    kisa: 'Açık',
    title: 'İş alımı açık — durdurmak için tıkla',
    tone: 'green',
    help: 'Runner bu projeden yeni iş alıyor. Durdurursan sunucu runner\'a yeni iş vermez; o an süren iş bitene kadar sürer. Yeni projeler açık başlar.',
}

const KAPALI = {
    button: 'İş alımı: Durduruldu',
    kisa: 'Durdu',
    title: 'İş alımı durduruldu — yeniden açmak için tıkla',
    tone: 'amber',
    help: 'Sunucu bu projede runner\'a yeni iş vermiyor; açık işler sırada bekliyor. Süren iş varsa bitene kadar sürer. Yeniden başlatmak için düğmeye bas.',
}

/** Bilgisayardaki runner ayarı ayrıca açık olmalı — iki anahtar birlikte çalışır. */
export const RUNNER_NOTU = 'Runner\'ın bilgisayardaki ayarı (AcrClaw → Config Manager) da açık olmalı.'

/** Anahtarın ekran metni. Bilinmeyen değer (alan gelmedi) açık sayılır: sunucu varsayılanı açıktır. */
export function isAlimiEtiketi(enabled) {
    return enabled === false || enabled === 0 || enabled === '0' ? KAPALI : ACIK
}

/** Durdurmadan önce sorulacak soru; açarken soru yok (null). */
export function durdurmaSorusu(enabled, projectName = '') {
    if (isAlimiEtiketi(enabled) === KAPALI) return null
    const ad = projectName ? `"${projectName}" projesinde ` : ''
    return `${ad}iş alımı durdurulsun mu? Runner yeni iş almaz; süren iş bitene kadar sürer.`
}
