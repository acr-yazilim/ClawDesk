// İndirme kartları için saf yardımcılar (DOM/Vue bağımsız — node --test ile test edilir).
// Sürümün tek kaynağı DownloadController'dır; anasayfa onu /api/downloads'tan okur, elle yazmaz.

const VERSION_RE = /^\d+(\.\d+){0,3}$/

/** /api/downloads yanıtından platform listesi; beklenmeyen biçim → boş nesne. */
export function downloadsFrom(data) {
    const list = data?.downloads
    return list && typeof list === 'object' && !Array.isArray(list) ? list : {}
}

/** Ekranda gösterilecek sürüm ("v1.3.6"); geçersiz/boş sürüm → null (yanlış numara gösterilmez). */
export function versionLabel(info) {
    const raw = typeof info?.version === 'string' ? info.version.trim().replace(/^v/i, '') : ''
    return VERSION_RE.test(raw) ? `v${raw}` : null
}

/** Kart alt satırı: "Apple Silicon & Intel • v1.3.6"; sürüm yoksa yalnız ön ek. */
export function platformLine(prefix, info) {
    const v = versionLabel(info)
    return v ? `${prefix} • ${v}` : prefix
}
