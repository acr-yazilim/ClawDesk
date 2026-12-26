// Runner durumu için saf yardımcılar (DOM/Vue bağımsız — node --test ile test edilir).
// Sunucu durumu (never/online/silent) hesaplar; burada yalnız ekrana dökülür.

export const STATE_LABELS = {
    never: { text: 'Henüz bağlanmadı', tone: 'gray' },
    online: { text: 'Çalışıyor', tone: 'green' },
    silent: { text: 'Sessiz', tone: 'amber' },
}

export function stateLabel(state) {
    return STATE_LABELS[state] || STATE_LABELS.never
}

/**
 * "3 dk önce", "2 sa önce", "4 gün önce". Geçersiz/boş tarih → "hiç".
 * `now` test için verilebilir.
 */
export function timeAgo(iso, now = Date.now()) {
    if (!iso) return 'hiç'
    const t = Date.parse(iso)
    if (Number.isNaN(t)) return 'hiç'
    const minutes = Math.max(0, Math.floor((now - t) / 60000))
    if (minutes < 1) return 'az önce'
    if (minutes < 60) return `${minutes} dk önce`
    const hours = Math.floor(minutes / 60)
    if (hours < 24) return `${hours} sa önce`
    return `${Math.floor(hours / 24)} gün önce`
}

/** Sessizlik eşiği girişini sınırlar; sayı değilse varsayılan. */
export function clampMinutes(value, min = 5, max = 240, fallback = 15) {
    const n = Number.parseInt(value, 10)
    if (Number.isNaN(n)) return fallback
    return Math.min(max, Math.max(min, n))
}

/** Telegram bağlantı özeti (kullanıcıya gösterilecek tek cümle). */
export function telegramSummary(tg) {
    if (!tg) return 'Telegram bağlı değil.'
    if (tg.linked && tg.mode === 'own') return `Kendi botunuz (@${tg.bot_username}) ile bağlı.`
    if (tg.linked) return `Platform botu (@${tg.bot_username}) ile bağlı.`
    if (tg.admin_fallback) return 'Bağlı değil — yönetici olarak platform yönetici sohbetinden alıyorsunuz.'
    return 'Telegram bağlı değil — uyarılar gönderilmez, yalnız bu sayfada görünür.'
}
