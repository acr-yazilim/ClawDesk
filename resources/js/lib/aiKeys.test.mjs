// node --test resources/js/lib/aiKeys.test.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { emptyKeyForm, validateKeyForm, toKeyPayload, keyStatus, mcpCommand, proposalStatus, proposalSummary, canDecide } from './aiKeys.js'

test('form doğrulama: ad, yetki, süre', () => {
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: '  ' }), 'Anahtara bir ad verin (ör. Claude Code).')
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: 'x'.repeat(101) }), 'Ad en çok 100 karakter olabilir.')
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: 'a', scopes: [] }), 'En az bir yetki seçin.')
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: 'a', expiresDays: 0 }), 'Süre 1 ile 3650 gün arasında olmalı.')
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: 'Claude Code', expiresDays: '30' }), null)
  assert.equal(validateKeyForm({ ...emptyKeyForm(), name: 'Claude Code' }), null)
})

test('yük: tekil yetki, isteğe bağlı proje ve süre', () => {
  assert.deepEqual(toKeyPayload({ name: ' Claude ', scopes: ['read', 'read', 'proposals.create'], projectIds: [], expiresDays: null }),
    { name: 'Claude', scopes: ['read', 'proposals.create'] })
  assert.deepEqual(toKeyPayload({ name: 'C', scopes: ['read'], projectIds: ['3', 5], expiresDays: '30' }),
    { name: 'C', scopes: ['read'], project_ids: [3, 5], expires_days: 30 })
})

test('anahtar durumu', () => {
  const now = new Date('2026-10-21T08:00:00Z')
  assert.equal(keyStatus({ revoked_at: '2026-10-20T00:00:00Z' }, now).text, 'İptal edildi')
  assert.equal(keyStatus({ expires_at: '2026-10-21T07:59:00Z' }, now).text, 'Süresi doldu')
  assert.equal(keyStatus({ expires_at: '2026-10-22T00:00:00Z' }, now).text, 'Etkin')
  assert.equal(keyStatus({}, now).tone, 'green')
})

test('Claude Code komutu: adres sonundaki eğik çizgi temizlenir', () => {
  assert.equal(mcpCommand('dak_abc', 'https://claw.example.com/'),
    'claude mcp add --transport http --scope user acr-claw https://claw.example.com/api/mcp --header "Authorization: Bearer dak_abc"')
})

test('öneri durumu, özeti ve karar düğmesi', () => {
  assert.equal(proposalStatus({ status: 'pending' }).text, 'Onay bekliyor')
  assert.equal(proposalStatus({ status: 'tuhaf' }).text, 'tuhaf')
  assert.equal(proposalSummary({ kind: 'todo', payload: { title: 'Aylık karar' } }), 'İş: Aylık karar')
  assert.equal(proposalSummary({ kind: 'schedule', payload: { kind: 'job', title: 'Kervan', schedule: 'recurring', cron: '45 3 21 * *' } }),
    'Runner işi: Kervan · yinelenen (45 3 21 * *)')
  assert.equal(proposalSummary({ kind: 'schedule', payload: { kind: 'reminder', title: 'Teslim', schedule: 'once', run_at: '2026-11-21T09:00' } }),
    'Hatırlatma: Teslim · tek sefer (2026-11-21T09:00)')
  assert.equal(canDecide({ status: 'pending' }), true)
  assert.equal(canDecide({ status: 'approved' }), false)
})
