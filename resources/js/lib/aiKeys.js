// Yapay zekâ anahtarları ve öneriler sayfasının saf mantığı (docs/MCP.md). Test: node --test resources/js/lib/aiKeys.test.mjs

export const SCOPE_LABELS = {
  read: 'Okuma',
  'projects.write': 'Proje açma',
  'devices.write': 'Cihaz yönetimi',
  'reminders.write': 'Hatırlatma kurma',
  'schedules.pause': 'Görev durdurma',
  'proposals.create': 'Öneri (Telegram onaylı)',
}

export const emptyKeyForm = () => ({ name: '', scopes: ['read'], projectIds: [], expiresDays: null })

/** Hata metni ya da null */
export function validateKeyForm(f) {
  const name = (f.name || '').trim()
  if (!name) return 'Anahtara bir ad verin (ör. Claude Code).'
  if (name.length > 100) return 'Ad en çok 100 karakter olabilir.'
  if (!Array.isArray(f.scopes) || f.scopes.length === 0) return 'En az bir yetki seçin.'
  if (f.expiresDays !== null && f.expiresDays !== '' && !(Number.isInteger(Number(f.expiresDays)) && Number(f.expiresDays) >= 1 && Number(f.expiresDays) <= 3650)) {
    return 'Süre 1 ile 3650 gün arasında olmalı.'
  }
  return null
}

export function toKeyPayload(f) {
  const p = { name: f.name.trim(), scopes: [...new Set(f.scopes)] }
  if (f.projectIds?.length) p.project_ids = f.projectIds.map(Number)
  if (f.expiresDays !== null && f.expiresDays !== '') p.expires_days = Number(f.expiresDays)
  return p
}

export function keyStatus(k, now = new Date()) {
  if (k.revoked_at) return { text: 'İptal edildi', tone: 'red' }
  if (k.expires_at && new Date(k.expires_at) <= now) return { text: 'Süresi doldu', tone: 'amber' }
  return { text: 'Etkin', tone: 'green' }
}

/** Claude Code'a ekleme komutu (anahtar yalnız oluşturma anında bilinir). --scope user: bağlantı her klasörde geçerli olur */
export function mcpCommand(token, appUrl) {
  const url = `${String(appUrl || '').replace(/\/+$/, '')}/api/mcp`
  return `claude mcp add --transport http --scope user acr-claw ${url} --header "Authorization: Bearer ${token}"`
}

const PROPOSAL_STATUS = {
  pending: { text: 'Onay bekliyor', tone: 'blue' },
  approved: { text: 'Onaylandı', tone: 'green' },
  rejected: { text: 'Reddedildi', tone: 'red' },
  expired: { text: 'Süresi doldu', tone: 'amber' },
  failed: { text: 'Uygulanamadı', tone: 'red' },
}
export const proposalStatus = (p) => PROPOSAL_STATUS[p.status] || { text: p.status, tone: 'gray' }

export function proposalSummary(p) {
  const y = p.payload || {}
  if (p.kind === 'todo') return `İş: ${y.title || ''}`
  const tur = y.kind === 'job' ? 'Runner işi' : 'Hatırlatma'
  const zaman = y.schedule === 'recurring' ? `yinelenen (${y.cron || '?'})` : `tek sefer (${y.run_at || '?'})`
  return `${tur}: ${y.title || ''} · ${zaman}`
}

export const canDecide = (p) => p.status === 'pending'
