<template>
  <div class="max-w-4xl mx-auto space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold text-white">{{ t('ai.title') }}</h1>
        <p class="text-sm text-gray-400 mt-1">{{ t('ai.subtitle') }}</p>
      </div>
      <button v-if="meta && !form" @click="startNew" data-test="new-key"
        class="pn-dugme pn-dugme--ana">
        {{ t('common.create') }}
      </button>
    </div>

    <div v-if="loading" class="text-center py-16 text-gray-500">Yükleniyor...</div>
    <div v-else-if="loadError" class="glass rounded-xl p-4 text-sm text-red-400">{{ loadError }}</div>

    <template v-else-if="meta">
      <!-- Yeni oluşturulan anahtar: yalnız bir kez görünür -->
      <section v-if="created" data-test="created-key" class="rounded-2xl border border-emerald-500/40 bg-emerald-500/5 p-5 space-y-3">
        <h2 class="text-white font-semibold">Anahtar oluşturuldu: {{ created.key.name }}</h2>
        <p class="text-sm text-amber-200">Anahtar yalnız şimdi görünür. Sayfadan çıkınca bir daha gösterilmez; kaybederseniz iptal edip yenisini açın.</p>
        <div class="space-y-1">
          <div class="text-xs text-gray-400">Anahtar</div>
          <div class="flex gap-2">
            <code class="flex-1 break-all bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-xs text-emerald-200">{{ created.token }}</code>
            <button class="btn-sm" @click="copy(created.token)">Kopyala</button>
          </div>
        </div>
        <div class="space-y-1">
          <div class="text-xs text-gray-400">Claude Code'a eklemek için terminalde çalıştırın</div>
          <div class="flex gap-2">
            <code class="flex-1 break-all bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-xs text-gray-200">{{ command }}</code>
            <button class="btn-sm" @click="copy(command)">Kopyala</button>
          </div>
        </div>
        <button class="btn-sm" @click="created = null">Kaydettim, kapat</button>
      </section>

      <!-- Form -->
      <section v-if="form" data-test="key-form" class="glass rounded-2xl p-5 space-y-4">
        <h2 class="text-white font-semibold">Yeni anahtar</h2>
        <label class="block text-xs text-gray-400">Ad
          <input v-model="form.name" maxlength="100" placeholder="Ör. Claude Code (Mac)"
            class="mt-1 bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none">
        </label>

        <div class="space-y-2">
          <div class="text-xs text-gray-400">Yetkiler</div>
          <label v-for="s in meta.scopes" :key="s.scope" class="flex items-start gap-2 text-sm text-gray-300">
            <input v-model="form.scopes" type="checkbox" :value="s.scope" class="mt-1 accent-indigo-500">
            <span><span class="text-white">{{ SCOPE_LABELS[s.scope] || s.scope }}</span> — <span class="text-gray-400">{{ s.description }}</span></span>
          </label>
        </div>

        <div class="space-y-2">
          <div class="text-xs text-gray-400">Projeler (hiçbirini seçmezseniz anahtar bütün projelerinizi görür)</div>
          <div class="flex flex-wrap gap-3">
            <label v-for="p in meta.projects" :key="p.id" class="flex items-center gap-2 text-sm text-gray-300">
              <input v-model="form.projectIds" type="checkbox" :value="p.id" class="accent-indigo-500"> {{ p.name }}
            </label>
            <span v-if="!meta.projects.length" class="text-sm text-gray-500">Henüz projeniz yok.</span>
          </div>
        </div>

        <label class="block text-xs text-gray-400 max-w-xs">Geçerlilik süresi (gün; boş = süresiz)
          <input v-model="form.expiresDays" type="number" min="1" max="3650"
            class="mt-1 bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none">
        </label>

        <div class="flex gap-2">
          <button @click="save" :disabled="busy" data-test="save-key"
            class="px-4 py-2 rounded-lg text-sm font-medium bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">Oluştur</button>
          <button @click="form = null" class="btn-sm">Vazgeç</button>
        </div>
      </section>

      <p v-if="message" :class="messageError ? 'text-red-400' : 'text-emerald-300'" class="text-sm" data-test="message">{{ message }}</p>

      <!-- Öneriler -->
      <section class="glass rounded-2xl p-5 space-y-3">
        <h2 class="text-white font-semibold">Öneriler</h2>
        <p v-if="!proposals.length" class="text-sm text-gray-500">Henüz öneri yok.</p>
        <ul class="divide-y divide-white/5">
          <li v-for="p in proposals" :key="p.id" class="py-3 space-y-1" :data-test="`proposal-${p.id}`">
            <div class="flex flex-wrap items-center gap-2">
              <span class="badge" :class="toneClass(proposalStatus(p).tone)">{{ proposalStatus(p).text }}</span>
              <span class="text-sm text-white">#{{ p.id }} {{ proposalSummary(p) }}</span>
            </div>
            <div class="text-xs text-gray-500">Proje: {{ p.project || '?' }} · Anahtar: {{ p.key || '?' }}</div>
            <pre v-if="p.payload?.body || p.payload?.description" class="text-xs text-gray-300 whitespace-pre-wrap bg-gray-950 rounded-lg p-2">{{ p.payload.body || p.payload.description }}</pre>
            <div v-if="p.error" class="text-xs text-red-300">{{ p.error }}</div>
            <div v-if="canDecide(p)" class="flex gap-2 pt-1">
              <button class="btn-sm" :disabled="busy" @click="decide(p, 'approve')">Onayla</button>
              <button class="btn-sm" :disabled="busy" @click="decide(p, 'reject')">❌ Reddet</button>
            </div>
          </li>
        </ul>
      </section>

      <!-- Anahtarlar -->
      <section class="glass rounded-2xl p-5 space-y-3">
        <h2 class="text-white font-semibold">Anahtarlar</h2>
        <p v-if="!keys.length" class="text-sm text-gray-500">Henüz anahtar yok.</p>
        <ul class="divide-y divide-white/5">
          <li v-for="k in keys" :key="k.id" class="py-3 flex flex-wrap items-center justify-between gap-2" :data-test="`key-${k.id}`">
            <div class="space-y-1">
              <div class="flex items-center gap-2">
                <span class="text-sm text-white">{{ k.name }}</span>
                <code class="text-xs text-gray-500">{{ k.prefix }}…</code>
                <span class="badge" :class="toneClass(keyStatus(k).tone)">{{ keyStatus(k).text }}</span>
              </div>
              <div class="text-xs text-gray-500">
                {{ k.scopes.map((s) => SCOPE_LABELS[s] || s).join(', ') }}
                · Son kullanım: {{ k.last_used_at ? fmt(k.last_used_at) : 'hiç' }}
                <template v-if="k.expires_at"> · Bitiş: {{ fmt(k.expires_at) }}</template>
              </div>
            </div>
            <button v-if="k.active" class="btn-sm" :disabled="busy" @click="revoke(k)">İptal et</button>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import {
  SCOPE_LABELS, emptyKeyForm, validateKeyForm, toKeyPayload, keyStatus,
  mcpCommand, proposalStatus, proposalSummary, canDecide,
} from '../lib/aiKeys.js'
import { useI18n } from '../lib/i18n.js'

const { t } = useI18n()

const meta = ref(null)        // { scopes, projects }
const keys = ref([])
const proposals = ref([])
const loading = ref(true)
const loadError = ref('')
const busy = ref(false)
const message = ref('')
const messageError = ref(false)
const form = ref(null)
const created = ref(null)     // { key, token } — yalnız oluşturma anında

const command = computed(() => created.value ? mcpCommand(created.value.token, window.location.origin) : '')

const toneClass = (tone) => ({
  green: 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30',
  amber: 'bg-amber-500/15 text-amber-300 border border-amber-500/30',
  red: 'bg-red-500/15 text-red-300 border border-red-500/30',
  blue: 'bg-indigo-500/15 text-indigo-300 border border-indigo-500/30',
}[tone] || 'bg-white/5 text-gray-400 border border-white/10')

const say = (text, isError = false) => { message.value = text; messageError.value = isError }
const errorText = (e, fallback) => {
  const errors = e?.response?.data?.errors
  if (errors) return Object.values(errors).flat()[0] || fallback
  return e?.response?.data?.message || fallback
}
const fmt = (iso) => new Date(iso).toLocaleString('tr-TR', { dateStyle: 'short', timeStyle: 'short' })

const load = async () => {
  try {
    const [m, k, p] = await Promise.all([
      axios.get('/api/admin/ai/scopes'),
      axios.get('/api/admin/ai/keys'),
      axios.get('/api/admin/ai/proposals'),
    ])
    meta.value = m.data
    keys.value = k.data.keys
    proposals.value = p.data.proposals
    loadError.value = ''
  } catch (e) {
    loadError.value = e?.response?.status === 404
      ? 'Yapay zekâ anahtarları henüz açık değil.'
      : errorText(e, 'Yüklenemedi.')
  } finally {
    loading.value = false
  }
}

const run = async (fn) => {
  busy.value = true
  try { await fn() } finally { busy.value = false }
}

const startNew = () => { form.value = emptyKeyForm(); created.value = null; say('') }

const save = () => run(async () => {
  const err = validateKeyForm(form.value)
  if (err) { say(err, true); return }
  try {
    const { data: res } = await axios.post('/api/admin/ai/keys', toKeyPayload(form.value))
    created.value = { key: res.key, token: res.token }
    form.value = null
    await load()
    say('')
  } catch (e) { say(errorText(e, 'Oluşturulamadı.'), true) }
})

const revoke = (k) => run(async () => {
  if (!confirm(`"${k.name}" anahtarı iptal edilsin mi? Bu anahtarla bağlanan araç hemen erişimini kaybeder.`)) return
  try {
    await axios.delete(`/api/admin/ai/keys/${k.id}`)
    await load()
    say('Anahtar iptal edildi.')
  } catch (e) { say(errorText(e, 'İptal edilemedi.'), true) }
})

const decide = (p, action) => run(async () => {
  try {
    const { data: res } = await axios.post(`/api/admin/ai/proposals/${p.id}/decide`, { action })
    say(res.message)
  } catch (e) { say(errorText(e, 'Yapılamadı.'), true) }
  await load()
})

const copy = async (text) => {
  try { await navigator.clipboard.writeText(text); say('Kopyalandı.') } catch { say('Kopyalanamadı; elle seçip kopyalayın.', true) }
}

onMounted(load)
</script>

<style scoped>
.btn-sm {
  padding: 0.375rem 0.75rem;
  border-radius: 0.5rem;
  font-size: 0.75rem;
  font-weight: 500;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #e5e7eb;
  cursor: pointer;
  transition: background 0.15s;
}
.btn-sm:hover { background: rgba(255, 255, 255, 0.1); }
.btn-sm:disabled { opacity: 0.4; cursor: default; }
</style>
