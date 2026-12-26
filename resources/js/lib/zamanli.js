// Zamanlı iş etiketi için saf yardımcılar (DOM/Vue bağımsız — node --test ile test edilir).
// Sunucu alanı `zamanli` (AdminApiController::project): işi zamanlı görevin bir turu açtıysa {gorev, an},
// değilse null. Etiket işin durumundan bağımsızdır: işin nereden doğduğunu söyler (26.10.2026, Aydın:
// "açık ve zamanlıysa zamanlı etiketi de olsun"). Kart ve ayrıntı penceresi aynı metni buradan okur.

export const ZAMANLI_ETIKETI = '⏰ Zamanlı'

/** Etiket gösterilsin mi? Alan yoksa (eski sunucu yanıtı) ya da null ise hayır. */
export function zamanliMi(todo) {
    return !!(todo && todo.zamanli)
}

/**
 * Durum ve karar uçlarının döndürdüğü iş `zamanli` alanını taşımaz; mağaza kartı o yanıtla değiştirir. İşin kökeni
 * değişmez: alan yanıtta yoksa eski nesneden taşınır, etiket durum değişince kaybolmaz.
 */
export function zamanliKoru(eski, yeni) {
    if (!yeni || yeni.zamanli !== undefined || !eski || eski.zamanli === undefined) return yeni
    return { ...yeni, zamanli: eski.zamanli }
}

/** Etiketin üstüne gelince görünen açıklama: görev adı ve turun planlandığı an (İstanbul saati). */
export function zamanliIpucu(zamanli, saatDilimi = 'Europe/Istanbul') {
    if (!zamanli) return ''
    const parcalar = ['Zamanlı görevden açıldı']
    if (zamanli.gorev) parcalar.push(`görev: ${zamanli.gorev}`)
    const an = zamanli.an ? new Date(zamanli.an) : null
    if (an && !Number.isNaN(an.getTime())) parcalar.push(`tur: ${anMetni(an, saatDilimi)}`)
    return parcalar.join(' · ')
}

/** "25.10.2026 20:40" biçimi; tarayıcı ve node aynı sonucu versin diye parçalardan kurulur. */
function anMetni(an, saatDilimi) {
    const p = anParcalari(an, saatDilimi)
    return `${p.day}.${p.month}.${p.year} ${p.hour}:${p.minute}`
}

function anParcalari(an, saatDilimi) {
    return Object.fromEntries(new Intl.DateTimeFormat('tr-TR', {
        timeZone: saatDilimi, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(an).map(x => [x.type, x.value]))
}

// ── Plan anı, gecikme, sonraki çalışma (04.11.2026, Aydın: "zamanlı yazanlarda ne zaman yapılacağı, yapılmadıysa ne
// kadar geciktiği yazsın"). Gecikme YALNIZ burada hesaplanır; iş kartı, ayrıntı penceresi ve zamanlı görev listesi
// aynı satırı buradan alır. Sunucu yalnız anları verir (UTC, ISO 8601); gösterim görevin saat diliminde.

/** İşin bittiği sayılan durumlar (App\Models\Todo::FINISHED_STATUSES ile aynı). */
export const BITMIS_DURUMLAR = ['done', 'closed']

/** Parça tonunun Tailwind sınıfı (iş kartı, ayrıntı penceresi, görev listesi aynı renkleri kullanır). */
export const ZAMAN_TONU = { gri: 'text-gray-400', kirmizi: 'text-red-300', sari: 'text-amber-300', yesil: 'text-emerald-400/80' }

/** Planlanan andan bu kadar dakika sonra biten iş "geç bitti" sayılır; altı "zamanında". */
export const GEC_ESIGI_DK = 60

/** Süreyi en büyük iki birimle sade Türkçe yazar: "2 gün 22 saat", "5 saat 10 dk", "12 dk". */
export function sureMetni(ms) {
    const dk = Math.floor(Math.max(0, ms) / 60000)
    if (dk < 1) return "1 dk'dan az"
    const gun = Math.floor(dk / 1440)
    const saat = Math.floor((dk % 1440) / 60)
    const dakika = dk % 60
    if (gun > 0) return saat > 0 ? `${gun} gün ${saat} saat` : `${gun} gün`
    if (saat > 0) return dakika > 0 ? `${saat} saat ${dakika} dk` : `${saat} saat`
    return `${dakika} dk`
}

/** "01.11 20:40"; yıl şimdiki yıldan farklıysa "01.11.2025 20:40". */
export function kisaAn(an, saatDilimi, simdi = new Date()) {
    const p = anParcalari(an, saatDilimi)
    const yil = anParcalari(simdi, saatDilimi).year
    return `${p.day}.${p.month}${p.year === yil ? '' : '.' + p.year} ${p.hour}:${p.minute}`
}

function tarih(deger) {
    if (!deger) return null
    const d = new Date(deger)
    return Number.isNaN(d.getTime()) ? null : d
}

/**
 * Zaman satırının parçaları: [{ metin, ton }]. ton: 'gri' | 'kirmizi' | 'yesil' | 'sari'.
 *   an         — turun planlandığı an (ISO)
 *   saatDilimi — görevin saat dilimi
 *   durum      — işin durumu (open, in_progress, decision, review, done, closed)
 *   bitis      — işin bitiş anı (completed_at; ISO ya da null)
 *   sonraki    — görevin sonraki çalışma anı (ISO ya da null)
 */
export function zamanParcalari({ an, saatDilimi, durum, bitis, sonraki }, simdi = new Date()) {
    const tz = saatDilimi || 'Europe/Istanbul'
    const parcalar = []
    const plan = tarih(an)
    if (plan) {
        parcalar.push({ metin: `Plan: ${kisaAn(plan, tz, simdi)}`, ton: 'gri' })
        if (BITMIS_DURUMLAR.includes(durum)) {
            const son = tarih(bitis)
            const ad = durum === 'closed' ? 'Kapandı' : 'Bitti'
            if (son) {
                const fark = son.getTime() - plan.getTime()
                const gec = fark >= GEC_ESIGI_DK * 60000
                parcalar.push({
                    metin: `${ad}: ${kisaAn(son, tz, simdi)} · ${gec ? sureMetni(fark) + ' geç' : 'zamanında'}`,
                    ton: gec ? 'sari' : 'yesil',
                })
            } else {
                parcalar.push({ metin: ad, ton: 'yesil' })
            }
        } else if (durum) {
            const fark = simdi.getTime() - plan.getTime()
            parcalar.push(fark >= 60000
                ? { metin: `${sureMetni(fark)} gecikti`, ton: 'kirmizi' }
                : { metin: 'zamanı geldi', ton: 'gri' })
        }
    }
    const sira = tarih(sonraki)
    if (sira) parcalar.push({ metin: `Sonraki: ${kisaAn(sira, tz, simdi)}`, ton: 'gri' })
    return parcalar
}

/** İş kartı ve ayrıntı penceresi: zamanlı turdan doğan iş için zaman satırı; zamanlı değilse boş dizi. */
export function zamanliZaman(todo, simdi = new Date()) {
    if (!zamanliMi(todo)) return []
    const z = todo.zamanli
    return zamanParcalari({ an: z.an, saatDilimi: z.saat_dilimi, durum: todo.status, bitis: todo.completed_at, sonraki: z.sonraki }, simdi)
}

/** Zamanlı görev listesi: son runner turunun plan/gecikme parçaları (sonraki an listede ayrıca yazılı). */
export function turZamani(run, saatDilimi, simdi = new Date()) {
    if (!run || run.kind !== 'job' || !run.todo) return []
    return zamanParcalari({ an: run.scheduled_for, saatDilimi, durum: run.todo.status, bitis: run.todo.completed_at }, simdi)
        .filter(p => !p.metin.startsWith('Plan: '))
}
