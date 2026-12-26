// node --test resources/js/lib/schedules.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
    emptyForm, buildCron, parseCron, formFromTask, validateForm, toPayload,
    describeSchedule, outcomeLabel, canAct,
} from './schedules.js'

test('buildCron: seçiciden cron', () => {
    const f = emptyForm(3)
    assert.equal(buildCron({ ...f, freq: 'daily', time: '08:30' }), '30 8 * * *')
    assert.equal(buildCron({ ...f, freq: 'weekly', time: '09:00', days: [4, 1, 1] }), '0 9 * * 1,4', 'tekrar eden gün tekilleşir, sıralanır')
    assert.equal(buildCron({ ...f, freq: 'weekly', time: '09:00', days: [0] }), '0 9 * * 0', 'pazar = 0')
    assert.equal(buildCron({ ...f, freq: 'monthly', time: '10:05', monthDay: 1 }), '5 10 1 * *')
    assert.equal(buildCron({ ...f, freq: 'custom', cron: '  0  9 * *  1 ' }), '0 9 * * 1')
})

test('buildCron: geçersiz girdi null döner', () => {
    const f = emptyForm(3)
    assert.equal(buildCron({ ...f, freq: 'weekly', days: [] }), null)
    assert.equal(buildCron({ ...f, freq: 'weekly', days: [9] }), null)
    assert.equal(buildCron({ ...f, freq: 'daily', time: '24:00' }), null)
    assert.equal(buildCron({ ...f, freq: 'daily', time: '9:00' }), null)
    assert.equal(buildCron({ ...f, freq: 'monthly', monthDay: 31 }), null, 'ay sonu kayması olmasın: en çok 28')
    assert.equal(buildCron({ ...f, freq: 'custom', cron: '0 9 * * 1 2026' }), null)
})

test('parseCron ↔ buildCron gidiş-dönüş', () => {
    for (const cron of ['30 8 * * *', '0 9 * * 1,4', '5 10 1 * *', '0 9 * * 0']) {
        const back = buildCron({ ...emptyForm(1), ...parseCron(cron) })
        assert.equal(back, cron)
    }
    assert.deepEqual(parseCron('0 9 * * 1'), { freq: 'weekly', time: '09:00', days: [1] })
    assert.equal(parseCron('*/30 9 * * *').freq, 'custom')
    assert.equal(parseCron('0 9 * 1 *').freq, 'custom', 'ay alanı seçicide yok')
    assert.equal(parseCron('0 9 L * *').freq, 'custom')
    assert.equal(parseCron('').freq, 'custom')
})

test('formFromTask: kayıttan form', () => {
    const weekly = formFromTask({
        id: 7, kind: 'job', title: 'Yorum özeti', body: 'x', schedule: 'recurring', cron: '0 9 * * 1',
        priority: 'high', read_only: false, active: true, project: { id: 26, name: 'rotasinav' },
    })
    assert.equal(weekly.id, 7)
    assert.equal(weekly.project_id, 26)
    assert.equal(weekly.freq, 'weekly')
    assert.deepEqual(weekly.days, [1])
    assert.equal(weekly.read_only, false)

    const once = formFromTask({ id: 8, kind: 'reminder', title: 'T', schedule: 'once', run_at: '2026-10-20T10:30', active: true, project: { id: 1 } })
    assert.equal(once.run_at, '2026-10-20T10:30')

    const custom = formFromTask({ id: 9, kind: 'reminder', title: 'T', schedule: 'recurring', cron: '15 */2 * * *', active: true, project: { id: 1 } })
    assert.equal(custom.freq, 'custom')
    assert.equal(custom.cron, '15 */2 * * *', 'tanınmayan ifade olduğu gibi korunur')
    assert.equal(buildCron(custom), '15 */2 * * *')
})

test('validateForm', () => {
    const ok = { ...emptyForm(1), title: 'Bitiş ekranı' }
    assert.equal(validateForm(ok), '')
    assert.match(validateForm({ ...ok, project_id: null }), /proje/)
    assert.match(validateForm({ ...ok, title: '   ' }), /Başlık/)
    assert.match(validateForm({ ...ok, days: [] }), /gün/)
    assert.match(validateForm({ ...ok, time: '9' }), /SS:DD/)
    assert.match(validateForm({ ...ok, schedule: 'once', run_at: '' }), /Tarih/)
    assert.equal(validateForm({ ...ok, schedule: 'once', run_at: '2026-10-20T10:30' }), '')
    assert.match(validateForm({ ...ok, freq: 'custom', cron: 'bozuk' }), /5 alanlı/)
})

test('toPayload: API gövdesi', () => {
    const p = toPayload({ ...emptyForm('26'), title: '  Özet ', freq: 'weekly', days: [1], time: '09:00', kind: 'job' })
    assert.deepEqual(p, {
        kind: 'job', project_id: 26, title: 'Özet', body: '', schedule: 'recurring',
        priority: 'medium', read_only: true, active: true, cron: '0 9 * * 1', run_at: null,
    })
    const once = toPayload({ ...emptyForm(1), title: 'T', schedule: 'once', run_at: '2026-10-20T10:30' })
    assert.equal(once.cron, null)
    assert.equal(once.run_at, '2026-10-20T10:30')
})

test('describeSchedule', () => {
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '0 9 * * 1' }), 'Her pazartesi 09:00')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '0 9 * * 1,4' }), 'Her pazartesi ve perşembe 09:00')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '0 9 * * 0,1,3' }), 'Her pazartesi, çarşamba ve pazar 09:00')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '0 9 * * 0,1,2,3,4,5,6' }), 'Her gün 09:00')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '30 8 * * *' }), 'Her gün 08:30')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '5 10 1 * *' }), 'Her ayın 1. günü 10:05')
    assert.equal(describeSchedule({ schedule: 'recurring', cron: '15 */2 * * *' }), 'Özel: 15 */2 * * *')
    assert.equal(describeSchedule({ schedule: 'once', run_at: '2026-10-20T10:30' }), 'Tek sefer: 20.10.2026 10:30')
})

test('outcomeLabel ve canAct', () => {
    assert.equal(outcomeLabel(null).text, 'Henüz çalışmadı')
    assert.equal(outcomeLabel({ outcome: 'sent', delivery: 'no_channel' }).tone, 'red')
    assert.equal(outcomeLabel({ outcome: 'sent', delivery: 'sent', next_remind_local: '20.10.2026 09:00' }).tone, 'amber')
    assert.equal(outcomeLabel({ outcome: 'sent', delivery: 'sent', next_remind_local: null }).text, 'Gönderildi, yapılmadı')
    assert.equal(outcomeLabel({ outcome: 'finished' }).tone, 'green')
    assert.equal(outcomeLabel({ outcome: 'bilinmeyen' }).text, 'bilinmeyen', 'bilinmeyen sonuç olduğu gibi')

    assert.equal(canAct({ kind: 'reminder', outcome: 'sent' }), true)
    assert.equal(canAct({ kind: 'reminder', outcome: 'done' }), false)
    assert.equal(canAct({ kind: 'job', outcome: 'queued' }), false)
    assert.equal(canAct(null), false)
})
