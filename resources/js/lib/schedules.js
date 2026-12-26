// Zamanlı görevler paneli — saf mantık (Vue'suz; node --test ile test edilir).
// Sunucu cron ifadesi saklar; kullanıcı cron görmez: "her gün / her hafta / her ay"
// seçicisi cron üretir, kayıtlı cron da seçiciye geri çevrilir. Seçicinin
// üretemediği ifade "özel" olarak olduğu gibi korunur.
// Tasarım: docs/ZAMANLI-YONETIM.md 3.7.

// Cron haftanın günü: 0 = pazar … 6 = cumartesi. Liste pazartesiden başlar.
export const WEEKDAYS = [
    { value: 1, short: 'Pzt', long: 'pazartesi' },
    { value: 2, short: 'Sal', long: 'salı' },
    { value: 3, short: 'Çar', long: 'çarşamba' },
    { value: 4, short: 'Per', long: 'perşembe' },
    { value: 5, short: 'Cum', long: 'cuma' },
    { value: 6, short: 'Cmt', long: 'cumartesi' },
    { value: 0, short: 'Paz', long: 'pazar' },
]

const TIME_RE = /^([01]\d|2[0-3]):([0-5]\d)$/

/** Yeni görev formunun varsayılanı. */
export function emptyForm(projectId = null) {
    return {
        id: null,
        kind: 'reminder',
        project_id: projectId,
        title: '',
        body: '',
        schedule: 'recurring', // once | recurring
        freq: 'weekly',        // daily | weekly | monthly | custom
        time: '09:00',
        days: [1],
        monthDay: 1,
        cron: '',
        run_at: '',
        priority: 'medium',
        read_only: true,
        active: true,
    }
}

/** Seçiciden cron üretir; geçersizse null. */
export function buildCron(form) {
    if (form.freq === 'custom') {
        const c = String(form.cron || '').trim().replace(/\s+/g, ' ')
        return c.split(' ').length === 5 ? c : null
    }
    const m = TIME_RE.exec(String(form.time || ''))
    if (!m) return null
    const minute = Number(m[2])
    const hour = Number(m[1])

    if (form.freq === 'daily') return `${minute} ${hour} * * *`
    if (form.freq === 'weekly') {
        const days = [...new Set((form.days || []).map(Number))]
            .filter((d) => Number.isInteger(d) && d >= 0 && d <= 6)
            .sort((a, b) => a - b)
        return days.length ? `${minute} ${hour} * * ${days.join(',')}` : null
    }
    if (form.freq === 'monthly') {
        const d = Number(form.monthDay)
        return Number.isInteger(d) && d >= 1 && d <= 28 ? `${minute} ${hour} ${d} * *` : null
    }
    return null
}

const pad = (n) => String(n).padStart(2, '0')

/** Kayıtlı cron'u seçiciye çevirir: { freq, time, days, monthDay } — tanınmazsa freq: custom. */
export function parseCron(cron) {
    const parts = String(cron || '').trim().split(/\s+/)
    const custom = { freq: 'custom', cron: String(cron || '').trim() }
    if (parts.length !== 5) return custom

    const [mi, h, dom, mon, dow] = parts
    if (!/^\d{1,2}$/.test(mi) || !/^\d{1,2}$/.test(h) || mon !== '*') return custom
    const time = `${pad(Number(h))}:${pad(Number(mi))}`
    if (!TIME_RE.test(time)) return custom

    if (dom === '*' && dow === '*') return { freq: 'daily', time }
    if (dom === '*' && /^[0-6](,[0-6])*$/.test(dow)) {
        return { freq: 'weekly', time, days: dow.split(',').map(Number) }
    }
    if (/^\d{1,2}$/.test(dom) && Number(dom) >= 1 && Number(dom) <= 28 && dow === '*') {
        return { freq: 'monthly', time, monthDay: Number(dom) }
    }
    return custom
}

/** Sunucudaki görev kaydından düzenleme formu. */
export function formFromTask(task) {
    const form = {
        ...emptyForm(task.project?.id ?? null),
        id: task.id,
        kind: task.kind,
        title: task.title || '',
        body: task.body || '',
        schedule: task.schedule,
        priority: task.priority || 'medium',
        read_only: !!task.read_only,
        active: !!task.active,
    }
    if (task.schedule === 'once') {
        form.run_at = task.run_at || ''
    } else {
        Object.assign(form, parseCron(task.cron))
        if (form.freq === 'custom') form.cron = task.cron || ''
    }
    return form
}

/** Formdaki ilk hata (Türkçe) ya da ''. */
export function validateForm(form) {
    if (!form.project_id) return 'Bir proje seçin.'
    if (!String(form.title || '').trim()) return 'Başlık yazın.'
    if (form.schedule === 'once') {
        if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(String(form.run_at || ''))) return 'Tarih ve saat seçin.'
        return ''
    }
    if (form.freq === 'weekly' && !(form.days || []).length) return 'En az bir gün seçin.'
    if (!buildCron(form)) return form.freq === 'custom' ? 'Özel ifade 5 alanlı olmalı.' : 'Saat biçimi SS:DD olmalı.'
    return ''
}

/** API gövdesi (POST/PUT /api/admin/schedules). */
export function toPayload(form) {
    const base = {
        kind: form.kind,
        project_id: Number(form.project_id),
        title: String(form.title || '').trim(),
        body: String(form.body || ''),
        schedule: form.schedule,
        priority: form.priority || 'medium',
        read_only: !!form.read_only,
        active: !!form.active,
    }
    return form.schedule === 'once'
        ? { ...base, run_at: form.run_at, cron: null }
        : { ...base, cron: buildCron(form), run_at: null }
}

/** "Her pazartesi ve perşembe 09:00" gibi okunur zamanlama. */
export function describeSchedule(task) {
    if (task.schedule === 'once') {
        const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})$/.exec(String(task.run_at || ''))
        return m ? `Tek sefer: ${m[3]}.${m[2]}.${m[1]} ${m[4]}` : 'Tek sefer'
    }
    const p = parseCron(task.cron)
    if (p.freq === 'daily') return `Her gün ${p.time}`
    if (p.freq === 'weekly') {
        const names = WEEKDAYS.filter((d) => p.days.includes(d.value)).map((d) => d.long)
        if (names.length === 7) return `Her gün ${p.time}`
        const list = names.length > 1 ? `${names.slice(0, -1).join(', ')} ve ${names[names.length - 1]}` : names[0]
        return `Her ${list} ${p.time}`
    }
    if (p.freq === 'monthly') return `Her ayın ${p.monthDay}. günü ${p.time}`
    return `Özel: ${p.cron}`
}

/** Tur sonucu etiketi: { text, tone } (tone: green | amber | red | gray | blue). */
export function outcomeLabel(run) {
    if (!run) return { text: 'Henüz çalışmadı', tone: 'gray' }
    const o = run.outcome
    if (o === 'sent') {
        if (run.delivery === 'no_channel') return { text: 'Telegram bağlı değil', tone: 'red' }
        if (run.delivery === 'failed') return { text: 'Gönderilemedi', tone: 'red' }
        if (run.delivery === 'pending') return { text: 'Gönderiliyor', tone: 'blue' }
        return run.next_remind_local
            ? { text: 'Gönderildi, yanıt bekleniyor', tone: 'amber' }
            : { text: 'Gönderildi, yapılmadı', tone: 'gray' }
    }
    const map = {
        done: { text: 'Yapıldı', tone: 'green' },
        queued: { text: 'Kuyrukta / sürüyor', tone: 'blue' },
        finished: { text: 'Bitti', tone: 'green' },
        closed: { text: 'Bitmeden kapandı', tone: 'red' },
        expired: { text: 'Alınmadı, süresi geçti', tone: 'gray' },
        skipped_overlap: { text: 'Atlandı (önceki tur sürüyordu)', tone: 'gray' },
        skipped_subscription: { text: 'Atlandı (abonelik yok)', tone: 'red' },
    }
    return map[o] || { text: o || '—', tone: 'gray' }
}

/** Hatırlatma turunda panelden "Yaptım / ertele" gösterilsin mi? */
export function canAct(run) {
    return !!run && run.kind === 'reminder' && run.outcome === 'sent'
}
