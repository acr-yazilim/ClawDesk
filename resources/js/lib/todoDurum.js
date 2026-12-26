// İşin durum etiketi (05.11.2026). Saf mantık: ekranlar (AdminProject, PortalView) yalnız bunu kullanır; node --test ile sınanır.
// Karar cevaplanınca iş sunucuda 'decision' durumunda kalır: runner sırası gelince işi alır ve aynı oturumla sürdürür
// (LeaseService::pickDecision). Bu arada etiket "Karar Bekliyor" demez; cevabın alındığını ve işin sırada olduğunu söyler.
// Sunucu karşılığı: App\Models\Todo::statusLabel.

export const DURUM_ETIKETLERI = {
    open: 'Açık', in_progress: 'Devam Ediyor', review: 'İncelemede', done: 'Tamamlandı', closed: 'Kapatıldı',
    decision: 'Karar Bekliyor',
}

export const KARAR_VERILDI_ETIKETI = 'Karar verildi · sırada'

export const KARAR_VERILDI_NOTU = 'Karar alındı. Runner sırası gelince işe kaldığı yerden devam eder.'

/**
 * Karar cevaplanmış ama runner işi henüz almamış mı? Portal, sahibe yönelen sorunun cevap metnini almaz; cevaplandığını
 * decision_answered_at'tan anlar.
 */
export function kararCevaplandi(todo) {
    if (todo?.status !== 'decision') return false
    const metin = typeof todo.decision_answer === 'string' && todo.decision_answer.trim() !== ''
    const zaman = typeof todo.decision_answered_at === 'string' && todo.decision_answered_at !== ''
    return metin || zaman
}

/** Durum adının etiketi (süzgeç ve seçim kutuları için; işe bakmaz). */
export function durumAdi(status) {
    return DURUM_ETIKETLERI[status] || status
}

/** Bir işin rozetinde yazacak etiket. */
export function durumEtiketi(todo) {
    if (kararCevaplandi(todo)) return KARAR_VERILDI_ETIKETI
    return durumAdi(todo?.status)
}
